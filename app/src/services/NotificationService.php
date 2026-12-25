<?php
/**
 * In-app notifications (FR-25).
 *
 * Deliberately the simplest thing that meets the requirement: rows in a table, read by
 * the navigation bar. No e-mail, no SMS, no push service, no queue — the workflow has to
 * work on a laptop in a lab with no internet connection, and an external dependency that
 * is down is worse than none at all.
 *
 * The one design decision worth stating: a notification stores a translation KEY and its
 * parameters, never finished text. A student who was reading English when the item was
 * deposited and Arabic when they open the page sees the message in Arabic. Storing the
 * rendered sentence would freeze it in whichever language happened to be active at the
 * moment the event occurred, which on a bilingual campus is a bug waiting to happen.
 */
declare(strict_types=1);

final class NotificationService
{
    public function __construct(private PDO $db) {}

    /**
     * File a notification for one user.
     *
     * @param string $bodyKey    a translation key, e.g. 'notify.item_received'
     * @param array  $params     placeholder values for t()
     * @param string $linkRoute  the route the notification links to, or '' for none
     */
    public function push(
        int $userId,
        string $kind,
        string $bodyKey,
        array $params = [],
        string $linkRoute = '',
        array $linkParams = []
    ): void {
        $this->db->prepare(
            'INSERT INTO notifications (User_ID, Kind, Body_Key, Params, Link_Route, Link_Params)
             VALUES (:u, :k, :b, :p, :r, :lp)'
        )->execute([
            ':u'  => $userId,
            ':k'  => $kind,
            ':b'  => $bodyKey,
            ':p'  => $params === [] ? null : json_encode($params, JSON_UNESCAPED_UNICODE),
            ':r'  => $linkRoute === '' ? null : $linkRoute,
            ':lp' => $linkParams === [] ? null : json_encode($linkParams, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** How many unread notifications this user has (for the navigation-bar badge). */
    public function unreadCount(int $userId): int
    {
        $s = $this->db->prepare('SELECT COUNT(*) FROM notifications WHERE User_ID = :u AND Is_Read = 0');
        $s->execute([':u' => $userId]);
        return (int)$s->fetchColumn();
    }

    /**
     * This user's notifications, newest first, already rendered into the language they
     * are reading right now.
     *
     * @return array<int,array{id:int,kind:string,text:string,href:?string,is_read:bool,created_at:string}>
     */
    public function recent(int $userId, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $s = $this->db->prepare(
            'SELECT * FROM notifications WHERE User_ID = :u ORDER BY Created_At DESC, Notification_ID DESC LIMIT ' . $limit
        );
        $s->execute([':u' => $userId]);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $params = $r['Params'] ? (json_decode((string)$r['Params'], true) ?: []) : [];
            $href = null;
            if ($r['Link_Route']) {
                $lp = $r['Link_Params'] ? (json_decode((string)$r['Link_Params'], true) ?: []) : [];
                // Only a route this application actually serves can become a link, so a
                // damaged row can never produce an off-site destination.
                if (in_array((string)$r['Link_Route'], known_routes(), true)) {
                    $href = url((string)$r['Link_Route'], is_array($lp) ? $lp : []);
                }
            }
            $out[] = [
                'id'         => (int)$r['Notification_ID'],
                'kind'       => (string)$r['Kind'],
                'text'       => t((string)$r['Body_Key'], is_array($params) ? $params : []),
                'href'       => $href,
                'is_read'    => (int)$r['Is_Read'] === 1,
                'created_at' => (string)$r['Created_At'],
            ];
        }
        return $out;
    }

    /** Mark everything this user has as read. Scoped by User_ID, so it can only ever affect them. */
    public function markAllRead(int $userId): int
    {
        $s = $this->db->prepare('UPDATE notifications SET Is_Read = 1 WHERE User_ID = :u AND Is_Read = 0');
        $s->execute([':u' => $userId]);
        return $s->rowCount();
    }
}
