<?php
/** Report controllers: dashboard, create, list, search, view, close. */
declare(strict_types=1);

/**
 * Sort reference lists by the name the visitor will actually read.
 *
 * `ORDER BY Name` always sorted by the English name, so on an Arabic page the category
 * and location lists came out in English alphabetical order, which looks arbitrary to an
 * Arabic reader. COALESCE falls back to the English name for any row whose Arabic column
 * is still empty, so a partly-translated list stays in one sensible order.
 */
function ref_order_expr(): string
{
    return lang() === 'ar' ? 'COALESCE(NULLIF(Name_Ar, \'\'), Name)' : 'Name';
}
function ref_categories(): array
{
    return db()->query('SELECT * FROM categories ORDER BY ' . ref_order_expr())->fetchAll();
}
/**
 * The places a NEW report may name: the approved list only.
 *
 * A retired location is excluded here but never deleted, so a report filed against it
 * still resolves and still displays its real location. That is why the search filter
 * uses ref_locations_all() instead — a student looking for an older report must be able
 * to filter by where it actually was.
 */
function ref_locations(): array
{
    return db()->query('SELECT * FROM locations WHERE Is_Active = 1 ORDER BY ' . ref_order_expr())->fetchAll();
}

/** Every location, retired ones included, for filtering and for displaying history. */
function ref_locations_all(): array
{
    return db()->query('SELECT * FROM locations ORDER BY Is_Active DESC, ' . ref_order_expr())->fetchAll();
}

function ctl_dashboard(): void
{
    $u = require_login();
    $uid = (int)$u['User_ID'];
    $counts = [
        'active'     => (int)db()->query("SELECT COUNT(*) FROM reports WHERE Status IN ('Active','Matched')")->fetchColumn(),
        'my_reports' => (int)pdo_one('SELECT COUNT(*) FROM reports WHERE User_ID = :u', [':u' => $uid]),
        'my_matches' => (int)pdo_one('SELECT COUNT(*) FROM matches_ WHERE Claimant_ID = :u', [':u' => $uid]),
        // NOTE: each placeholder gets its own name. PDO with native prepares
        // (ATTR_EMULATE_PREPARES = false) rewrites a repeated :name into several
        // positional markers but still binds it once, which MySQL rejects with
        // SQLSTATE[HY093] "Invalid parameter number". SQLite tolerates the repeat,
        // so this only shows up on the production database.
        'unread'     => (int)pdo_one(
            'SELECT COUNT(*) FROM messages m JOIN conversations c ON c.Conversation_ID=m.Conversation_ID
             JOIN matches_ mt ON mt.Match_ID=c.Match_ID JOIN reports r ON r.Report_ID=mt.Found_Report_ID
             WHERE m.Is_Read=0 AND m.Sender_ID<>:sender AND (mt.Claimant_ID=:claimant OR r.User_ID=:owner)',
            [':sender' => $uid, ':claimant' => $uid, ':owner' => $uid]
        ),
    ];
    /**
     * The six most recent open reports, for the cards on the dashboard.
     *
     * Public card data only — title, type, category, location, time. The ownership clue and
     * any protected photograph are not selected here at all, so there is nothing on this page
     * to leak: the same separation the search results page makes, made by not asking.
     *
     * Bounded at six by the query itself rather than in the view, so the page cost does not
     * grow with the size of the table.
     */
    $latest = pdo_all(
        'SELECT r.Report_ID, r.Title, r.Report_Type, r.Created_At,
                c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar
           FROM reports r
           JOIN categories c ON c.Category_ID = r.Category_ID
           JOIN locations  l ON l.Location_ID = r.Location_ID
          WHERE r.Status IN (\'Active\', \'Matched\')
          ORDER BY r.Created_At DESC, r.Report_ID DESC
          LIMIT 6',
        []
    );

    render('dashboard', ['counts' => $counts, 'latest' => $latest]);
}

function ctl_report_new(): void
{
    $u = require_login();
    if (is_post()) {
        Csrf::check();
        $errors = [];
        $type = post('report_type') === 'Found' ? 'Found' : 'Lost';
        $title = trim((string)post('title'));
        $catId = (int)post('category_id');
        $locId = (int)post('location_id');
        $desc = trim((string)post('description'));
        $clue = trim((string)post('secret_clue'));
        $prompt = trim((string)post('clue_prompt'));

        if ($title === '') { $errors[] = t('val.title_required'); }
        if ($desc === '') { $errors[] = t('val.description_required'); }
        /*
         * Lengths, server-side.
         *
         * The form already carries the right maxlength on each of these, and that was the ONLY
         * limit: a submission from anything but a browser — a replayed request, a script, a
         * form with the attribute removed — reached the INSERT unchecked. The columns are
         * VARCHAR, so MySQL in strict mode refused the row with SQLSTATE[22001] while SQLite
         * stored it over-long. The browser's attribute is a convenience; this is the rule.
         *
         * The numbers are the columns'. If a column is widened, widen these and the form's
         * maxlength with it — they are one decision written in three places, and the test
         * suite asserts they agree.
         */
        foreach ([['title', $title, 150], ['description', $desc, MatchingService::DESCRIPTION_MAX], ['secret_clue', $clue, 255], ['clue_prompt', $prompt, 150]] as [$field, $value, $max]) {
            if (mb_strlen($value) > $max) {
                $errors[] = t('val.too_long', ['field' => t('field.' . $field), 'n' => num($max)]);
            }
        }
        if (!pdo_one('SELECT 1 FROM categories WHERE Category_ID = :c', [':c' => $catId])) { $errors[] = t('val.category_invalid'); }
        if (!pdo_one('SELECT 1 FROM locations WHERE Location_ID = :l', [':l' => $locId])) { $errors[] = t('val.location_invalid'); }
        if ($type === 'Found') {
            // What makes a clue fit to record — long enough to be a real ownership test, not
            // given away by the public hint, and saying something the listing does not
            // already show — is decided by MatchingService, in the one method the "I found
            // it" form calls too, against the same public text an answer will later be
            // compared with.
            foreach (MatchingService::clueProblems($clue, $prompt,
                app()->matching->listingText($title, $desc, $prompt, $catId, $locId)) as $problem) {
                $errors[] = t($problem);
            }
        }

        if ($errors) {
            render('report_form', ['categories' => ref_categories(), 'locations' => ref_locations(), 'old' => $_POST, 'errors' => $errors]);
            return;
        }
        $db = db();
        $db->beginTransaction();
        try {
            // Search_Text is the normalised copy the keyword search reads. It is built from
            // the two PUBLIC fields only — never from the private ownership clue below.
            $db->prepare('INSERT INTO reports (User_ID,Category_ID,Location_ID,Report_Type,Title,Description,Status,Search_Text)
                          VALUES (:u,:c,:l,:t,:ti,:d,\'Active\',:sx)')
               ->execute([':u' => (int)$u['User_ID'], ':c' => $catId, ':l' => $locId, ':t' => $type,
                          ':ti' => $title, ':d' => $desc,
                          ':sx' => SearchEngine::indexValue($title, $desc)]);
            $reportId = (int)$db->lastInsertId();
            if ($type === 'Found') {
                $db->prepare('INSERT INTO found_item_security (Report_ID,Secret_Clue,Clue_Prompt) VALUES (:r,:s,:p)')
                   ->execute([':r' => $reportId, ':s' => $clue, ':p' => $prompt !== '' ? $prompt : null]);
            }
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            flash('danger', t('val.report_save_failed'));
            redirect(url('reports/new'));
        }
        // optional image (protected when the report is a found item)
        if (!empty($_FILES['image']['name'])) {
            $res = app()->upload->store($_FILES['image'], $reportId, $type === 'Found');
            if (!$res['ok']) { flash('warning', $res['error']); }
        }
        app()->log->write((int)$u['User_ID'], 'REPORT_CREATED', 'Report', $reportId, $type);
        flash('success', t('msg.report_submitted'));
        redirect(url('reports/view', ['id' => $reportId]));
    }
    render('report_form', ['categories' => ref_categories(), 'locations' => ref_locations(), 'old' => []]);
}

function ctl_my_reports(): void
{
    $u = require_login();
    $rows = pdo_all(
        'SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar
         FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID JOIN locations l ON l.Location_ID=r.Location_ID
         WHERE r.User_ID = :u ORDER BY r.Created_At DESC',
        [':u' => (int)$u['User_ID']]
    );
    render('my_reports', ['reports' => $rows]);
}

/**
 * Public keyword search.
 *
 * Two different paths, because they want different things from the database:
 *
 *  - **No keyword** (just the type/category/location filters, or nothing at all): the
 *    database does the whole job — filter, order, count and page. That uses the existing
 *    composite index and stays fast however many reports there are.
 *
 *  - **With a keyword**: the database narrows the candidates with the structural filters
 *    only, and the ranking is done in PHP by SearchEngine, because the matching the brief
 *    asks for — Arabic/English synonyms, normalisation, partial words and typo tolerance —
 *    cannot be expressed in SQL that works on both MySQL and SQLite. The whole candidate
 *    set is ranked and only then cut into a page, so a highly relevant report can never be
 *    lost to an arbitrary limit, which is exactly what the old `LIMIT 100` did.
 *
 * The candidate set is bounded by SEARCH_SCAN_LIMIT purely so one query can never read an
 * unbounded number of rows. When the bound is reached the interface says so rather than
 * quietly presenting a partial answer.
 */
function ctl_search(): void
{
    // The RETURN VALUE is what the annotation loop below needs. This used to be a bare
    // `require_login();` and the loop then read `$u['User_ID']` from a variable that was
    // never assigned: PHP evaluated it as null, `(int)null` is 0, and no report is owned by
    // user 0 — so `_is_mine` was false for every row, including the viewer's own. The page
    // still rendered, which is why nothing caught it: the "this is your report" affordance
    // and the response count on your own reports simply never appeared, and every search
    // emitted two warnings into the error log.
    $u = require_login();
    $filters = [
        'type' => in_array(get('type'), ['Lost', 'Found'], true) ? get('type') : '',
        'category_id' => (string)get('category_id'),
        'location_id' => (string)get('location_id'),
        'q' => trim((string)get('q')),
    ];
    $perPage = 12;
    $page = max(1, (int)get('page', 1));
    $scanLimit = cfg_int('SEARCH_SCAN_LIMIT', 5000);

    $select = 'SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                      l.Name AS Location, l.Name_Ar AS Location_Ar
               FROM reports r
               JOIN categories c ON c.Category_ID = r.Category_ID
               JOIN locations  l ON l.Location_ID = r.Location_ID
               WHERE r.Status IN (\'Active\', \'Matched\')';
    $where = '';
    $args = [];
    if ($filters['type'] !== '') {
        $where .= ' AND r.Report_Type = :t';
        $args[':t'] = $filters['type'];
    }
    if (ctype_digit($filters['category_id'])) {
        $where .= ' AND r.Category_ID = :c';
        $args[':c'] = (int)$filters['category_id'];
    }
    if (ctype_digit($filters['location_id'])) {
        $where .= ' AND r.Location_ID = :l';
        $args[':l'] = (int)$filters['location_id'];
    }

    $t0 = microtime(true);
    $relaxed = false;
    $scanned = 0;
    $capped = false;

    if ($filters['q'] === '') {
        // ---- filter-only browsing: the database pages it -----------------------
        $total = (int)pdo_one(
            'SELECT COUNT(*) FROM reports r WHERE r.Status IN (\'Active\', \'Matched\')' . $where,
            $args
        );
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $pages);
        $results = pdo_all(
            $select . $where . ' ORDER BY r.Created_At DESC, r.Report_ID DESC LIMIT ' . $perPage
            . ' OFFSET ' . (($page - 1) * $perPage),
            $args
        );
    } else {
        // ---- keyword search: rank everything, then page ------------------------
        $candidates = pdo_all(
            $select . $where . ' ORDER BY r.Created_At DESC, r.Report_ID DESC LIMIT ' . ($scanLimit + 1),
            $args
        );
        $scanned = count($candidates);
        if ($scanned > $scanLimit) {
            $capped = true;
            array_pop($candidates);
            $scanned = $scanLimit;
        }
        $ranked = SearchEngine::rank($candidates, $filters['q']);
        $relaxed = $ranked['relaxed'];
        $total = count($ranked['rows']);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $pages);
        $results = array_slice($ranked['rows'], ($page - 1) * $perPage, $perPage);
    }
    $timing = (microtime(true) - $t0) * 1000.0;

    // Annotate just the rows on THIS page with what the viewer may do with each. Done
    // after paging, so the extra queries are bounded by the page size rather than by the
    // size of the result set.
    $uid = (int)$u['User_ID'];
    foreach ($results as $i => $row) {
        $isMine = (int)$row['User_ID'] === $uid;
        $results[$i]['_is_mine'] = $isMine;
        // countAllFor, not countFor: this number labels a button that opens the FULL list,
        // so it has to match what that list contains. See the method's own note.
        $results[$i]['_responses'] = $isMine ? app()->responses->countAllFor((int)$row['Report_ID']) : 0;
        $results[$i]['_my_response'] = $isMine
            ? null
            : app()->responses->byReportAndUser((int)$row['Report_ID'], $uid);
        // Whether the report carries a photograph the viewer is NOT allowed to see. The
        // card shows a placeholder for it rather than nothing, so a searcher can tell
        // that a photograph exists without being shown it.
        $results[$i]['_hidden_image'] = (int)pdo_one(
            'SELECT COUNT(*) FROM report_images WHERE Report_ID = :r AND Is_Protected = 1',
            [':r' => (int)$row['Report_ID']]
        ) > 0 && !$isMine;
    }

    render('search', [
        'categories'  => ref_categories(),
        // Everything, including retired places: a report filed last term at a location
        // that is no longer offered must still be findable by where it actually was.
        'locations'   => ref_locations_all(),
        'results'     => $results,
        'filters'     => $filters,
        'timing_ms'   => $timing,
        'total'       => $total,
        'page'        => $page,
        'pages'       => $pages,
        'per_page'    => $perPage,
        'relaxed'     => $relaxed,
        'capped'      => $capped,
        'scanned'     => $scanned,
        'scan_limit'  => $scanLimit,
        'highlight'   => $filters['q'] === '' ? [] : SearchEngine::highlightTerms($filters['q']),
        'understood'  => $filters['q'] === '' ? [] : SearchEngine::explain($filters['q']),
    ]);
}

function ctl_report_view(): void
{
    $u = require_login();
    $id = (int)get('id');
    $report = pdo_row(
        'SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                l.Name AS Location, l.Name_Ar AS Location_Ar,
                l.Campus_Area, l.Campus_Area_Ar, usr.Full_Name AS Owner
         FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID JOIN locations l ON l.Location_ID=r.Location_ID
         JOIN users usr ON usr.User_ID=r.User_ID WHERE r.Report_ID = :id',
        [':id' => $id]
    );
    if (!$report) {
        http_response_code(404);
        render('error', ['code' => 404, 'message' => t('error.404')]);
        return;
    }
    $isOwner = (int)$report['User_ID'] === (int)$u['User_ID'];

    // images: only those the viewer may see; note if a protected one is hidden
    $allImgs = pdo_all('SELECT * FROM report_images WHERE Report_ID = :r', [':r' => $id]);
    $images = []; $hasHidden = false;
    foreach ($allImgs as $img) {
        if (app()->upload->canView($img, $u)) { $images[] = $img; }
        elseif ((int)$img['Is_Protected']) { $hasHidden = true; }
    }

    $responses = app()->responses;
    $data = [
        'report' => $report, 'images' => $images, 'has_protected_hidden' => $hasHidden,
        'is_owner' => $isOwner, 'my_claim' => null, 'can_claim' => false, 'clue_prompt' => null,
        // What this viewer may do with the report, worked out once here rather than in
        // the template. A page that decides its own permissions tends to decide them
        // differently in two places.
        'my_response'     => $responses->byReportAndUser($id, (int)$u['User_ID']),
        'response_count'  => $isOwner ? $responses->countAllFor($id) : 0,
        'respond_refusal' => $isOwner ? 'own_report' : $responses->refuseReason($report, $u),
        'my_found_reports' => [],
        'my_lost_reports'  => [],
        'locations'       => [],
        'max_upload'      => UploadService::humanBytes(UploadService::effectiveMaxBytes()),
    ];
    if (!$isOwner) {
        if ((string)$report['Report_Type'] === 'Lost') {
            // A finder needs the approved locations and their own eligible Found reports.
            $data['locations'] = ref_locations();
            $data['my_found_reports'] = $responses->eligibleFoundReports((int)$u['User_ID']);
        } else {
            $data['my_lost_reports'] = $responses->eligibleLostReports((int)$u['User_ID']);
        }
    }
    if ($report['Report_Type'] === 'Found' && !$isOwner) {
        $data['clue_prompt'] = pdo_one('SELECT Clue_Prompt FROM found_item_security WHERE Report_ID = :r', [':r' => $id]);
        $data['my_claim'] = pdo_row('SELECT * FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u', [':r' => $id, ':u' => (int)$u['User_ID']]);
        $data['can_claim'] = in_array($report['Status'], ['Active', 'Matched'], true)
            && (!$data['my_claim'] || $data['my_claim']['Status'] === 'Pending');
        // The claimant's own open Lost reports in the same category, offered for linking so
        // both reports move together through Matched and Completed (Figure 5.5).
        $data['lost_candidates'] = pdo_all(
            'SELECT l.Report_ID, l.Title FROM reports l JOIN reports f ON f.Report_ID = :found
              WHERE l.User_ID = :uid AND l.Report_Type = \'Lost\' AND l.Status = \'Active\'
                AND l.Category_ID = f.Category_ID ORDER BY l.Created_At DESC',
            [':found' => $id, ':uid' => (int)$u['User_ID']]
        );
        if (!empty($_SESSION['_verify_feedback'][$id])) {
            $data['verify_feedback'] = $_SESSION['_verify_feedback'][$id];
            unset($_SESSION['_verify_feedback'][$id]);
        }
    }
    render('report_view', $data);
}

function ctl_report_close(): void
{
    $u = require_login();
    Csrf::check();
    $id = (int)get('id');
    $report = pdo_row('SELECT * FROM reports WHERE Report_ID = :id', [':id' => $id]);
    if ($report && (int)$report['User_ID'] === (int)$u['User_ID'] && in_array($report['Status'], ['Active', 'Matched'], true)) {
        db()->prepare("UPDATE reports SET Status='Closed' WHERE Report_ID = :id")->execute([':id' => $id]);
        app()->log->write((int)$u['User_ID'], 'REPORT_CLOSED', 'Report', $id);
        flash('success', t('msg.report_closed'));
    } else {
        // This branch did not exist. Closing a report that was already Closed — the Back
        // button case — or one that is not yours, or one that does not exist, fell straight
        // through to the redirect with no message at all: the page simply reappeared and the
        // person could not tell whether anything had happened. Every other state-changing
        // route in the project says why it refused; this one is now the same.
        flash('secondary', t('msg.not_allowed'));
    }
    redirect(url('reports/mine'));
}
