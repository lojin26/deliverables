-- ============================================================================
--  Campus Lost & Found — SQLite schema (for the local automated test harness).
--  Mirrors schema.mysql.sql. ENUM -> TEXT+CHECK; generated column -> partial
--  unique index. Run runtime with:  PRAGMA foreign_keys = ON;
-- ============================================================================
PRAGMA foreign_keys = ON;

CREATE TABLE users (
  User_ID           INTEGER PRIMARY KEY AUTOINCREMENT,
  Full_Name         TEXT NOT NULL,
  Email             TEXT NOT NULL UNIQUE,
  Password_Hash     TEXT NOT NULL,
  -- 'Security' is a MEU Campus Security officer, granted only by an administrator.
  -- Auth::register() can never produce it, so nobody can sign themselves up as one.
  -- An officer is NOT an administrator: the role carries the custody powers in
  -- src/services/CustodyService.php and nothing else.
  Role              TEXT NOT NULL DEFAULT 'Student' CHECK (Role IN ('Student','Staff','Security','Admin')),
  Account_Status    TEXT NOT NULL DEFAULT 'Pending' CHECK (Account_Status IN ('Pending','Active','Suspended')),
  Email_Verified_At TEXT NULL,
  Created_At        TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE email_verifications (
  Verification_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  User_ID         INTEGER NOT NULL REFERENCES users(User_ID) ON DELETE CASCADE,
  Token_Hash      TEXT NOT NULL,
  Expires_At      TEXT NOT NULL,
  Verified_At     TEXT NULL,
  Created_At      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE categories (
  Category_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  Name        TEXT NOT NULL UNIQUE,
  -- Arabic display name; NULL falls back to the English Name. See schema.mysql.sql.
  Name_Ar     TEXT NULL
);

CREATE TABLE locations (
  Location_ID    INTEGER PRIMARY KEY AUTOINCREMENT,
  Name           TEXT NOT NULL UNIQUE,
  Campus_Area    TEXT NOT NULL,
  -- Arabic display names; NULL falls back to the English columns.
  Name_Ar        TEXT NULL,
  Campus_Area_Ar TEXT NULL,
  -- A stable identifier for the place itself, independent of the auto-increment number
  -- this installation happened to assign: 'BLD_M1' means the same building on every
  -- install, while Location_ID 11 does not. tools/migrate.php matches on this
  -- column, which is what makes re-running the migration update in place instead of
  -- inserting a second copy. The single source of truth is src/search/locations.php.
  Code           TEXT NULL UNIQUE,
  -- Whether the place may be chosen for a NEW report. A location that is retired is
  -- marked inactive rather than deleted: reports filed against it keep a valid foreign
  -- key and still display their real location, and the historical record stays honest.
  Is_Active      INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX idx_loc_active ON locations (Is_Active);

CREATE TABLE reports (
  Report_ID   INTEGER PRIMARY KEY AUTOINCREMENT,
  User_ID     INTEGER NOT NULL REFERENCES users(User_ID),
  Category_ID INTEGER NOT NULL REFERENCES categories(Category_ID),
  Location_ID INTEGER NOT NULL REFERENCES locations(Location_ID),
  Report_Type TEXT NOT NULL CHECK (Report_Type IN ('Lost','Found')),
  Title       TEXT NOT NULL,
  Description TEXT NOT NULL,
  Status      TEXT NOT NULL DEFAULT 'Active' CHECK (Status IN ('Active','Matched','Completed','Closed')),
  -- Precomputed normalised copy of Title + Description, used only by the keyword search
  -- (see src/search/SearchEngine.php). It holds nothing that is not already shown to
  -- every signed-in user on the report page: the secret ownership clue in
  -- FOUND_ITEM_SECURITY is never written here. Nullable, because the search falls back
  -- to normalising on the fly for a row that has not been indexed, so the application is
  -- never in a broken state. Rebuild with tools/rebuild_search_index.php.
  Search_Text TEXT NULL,
  Created_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
-- No index on Search_Text, deliberately: the keyword search matches words anywhere
-- inside the text (LIKE '%word%'), a leading wildcard no B-tree index can serve.
-- The index below is the one that matters — it serves the filters that narrow the
-- candidate set before ranking runs in PHP.
CREATE INDEX idx_rep_search ON reports (Report_Type, Category_ID, Location_ID, Status);
CREATE INDEX idx_rep_user   ON reports (User_ID);

CREATE TABLE report_images (
  Image_ID     INTEGER PRIMARY KEY AUTOINCREMENT,
  Report_ID    INTEGER NOT NULL REFERENCES reports(Report_ID) ON DELETE CASCADE,
  File_Path    TEXT NOT NULL,
  Is_Protected INTEGER NOT NULL DEFAULT 0,
  Uploaded_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE found_item_security (
  Report_ID   INTEGER PRIMARY KEY REFERENCES reports(Report_ID) ON DELETE CASCADE,
  Secret_Clue TEXT NOT NULL,
  Clue_Prompt TEXT NULL
);

CREATE TABLE matches_ (
  Match_ID        INTEGER PRIMARY KEY AUTOINCREMENT,
  Found_Report_ID INTEGER NOT NULL REFERENCES reports(Report_ID),
  Claimant_ID     INTEGER NOT NULL REFERENCES users(User_ID),
  Lost_Report_ID  INTEGER NULL REFERENCES reports(Report_ID),
  Status          TEXT NOT NULL DEFAULT 'Pending' CHECK (Status IN ('Pending','Verified','Rejected','Cancelled')),
  Attempt_Count   INTEGER NOT NULL DEFAULT 0,
  Created_At      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Verified_At     TEXT NULL,
  UNIQUE (Found_Report_ID, Claimant_ID)
);
-- one Verified claim per found item (partial unique index == the MySQL generated-column trick):
CREATE UNIQUE INDEX uq_one_verified ON matches_(Found_Report_ID) WHERE Status = 'Verified';

CREATE TABLE conversations (
  Conversation_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  Match_ID        INTEGER NOT NULL UNIQUE REFERENCES matches_(Match_ID) ON DELETE CASCADE,
  Created_At      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE messages (
  Message_ID      INTEGER PRIMARY KEY AUTOINCREMENT,
  Conversation_ID INTEGER NOT NULL REFERENCES conversations(Conversation_ID) ON DELETE CASCADE,
  Sender_ID       INTEGER NOT NULL REFERENCES users(User_ID),
  -- May be '' when the message is an image on its own. That a message must carry text OR
  -- an attachment is enforced in ChatService rather than by a CHECK, deliberately:
  -- SQLite cannot add a CHECK to an existing table without rebuilding it, and rebuilding
  -- `messages` on a live installation would put real conversations at risk for a rule the
  -- single write path already enforces.
  Message_Text    TEXT NOT NULL,
  Attachment_ID   INTEGER NULL REFERENCES attachments(Attachment_ID),
  Sent_At         TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Is_Read         INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE handover_attempts (
  Attempt_ID         INTEGER PRIMARY KEY AUTOINCREMENT,
  Match_ID           INTEGER NOT NULL REFERENCES matches_(Match_ID) ON DELETE CASCADE,
  Attempt_No         INTEGER NOT NULL DEFAULT 1,
  Status             TEXT NOT NULL DEFAULT 'Awaiting_First'
                      CHECK (Status IN ('Awaiting_First','Awaiting_Second','Completed','Expired')),
  First_Confirmed_At TEXT NULL,
  Completed_At       TEXT NULL,
  Created_At         TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (Match_ID, Attempt_No)
);

CREATE TABLE confirmations (
  Confirmation_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  Attempt_ID      INTEGER NOT NULL REFERENCES handover_attempts(Attempt_ID) ON DELETE CASCADE,
  User_ID         INTEGER NOT NULL REFERENCES users(User_ID),
  Confirmed_At    TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (Attempt_ID, User_ID)
);

CREATE TABLE disputes (
  Dispute_ID        INTEGER PRIMARY KEY AUTOINCREMENT,
  Match_ID          INTEGER NULL REFERENCES matches_(Match_ID),
  Report_ID         INTEGER NULL REFERENCES reports(Report_ID),
  Raised_By_User_ID INTEGER NOT NULL REFERENCES users(User_ID),
  Assigned_Admin_ID INTEGER NULL REFERENCES users(User_ID),
  Description       TEXT NOT NULL,
  Status            TEXT NOT NULL DEFAULT 'Open' CHECK (Status IN ('Open','Under_Review','Resolved','Dismissed')),
  Resolution_Note   TEXT NULL,
  Created_At        TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Resolved_At       TEXT NULL,
  CHECK (Match_ID IS NOT NULL OR Report_ID IS NOT NULL)
);

CREATE TABLE activity_log (
  Log_ID      INTEGER PRIMARY KEY AUTOINCREMENT,
  User_ID     INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL,
  Action      TEXT NOT NULL,
  Entity_Type TEXT NULL,
  Entity_ID   INTEGER NULL,
  Details     TEXT NULL,
  Created_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_log_created ON activity_log (Created_At);

-- ============================================================================
-- SUPERVISED HANDOVER THROUGH MEU CAMPUS SECURITY (mirrors schema.mysql.sql)
-- ============================================================================
-- Four independent facts are kept in four places, so an invalid combination cannot be
-- represented:  reports.Status (the listing) · matches_.Status (who proved ownership) ·
-- custody.Status (where the item physically is) · handover_attempts.Status (who has
-- confirmed). The nine stages a user sees are DERIVED from those by
-- CustodyService::stage() and are never stored, so there is no second copy to drift.
-- "Received by Security" and "Ready for Collection" are deliberately ONE custody state:
-- an item held by security is by definition collectable.

CREATE TABLE custody (
  Custody_ID           INTEGER PRIMARY KEY AUTOINCREMENT,
  Match_ID             INTEGER NOT NULL UNIQUE REFERENCES matches_(Match_ID) ON DELETE CASCADE,
  -- Human reference (MEU-LF-2026-000123): an INDEX for the counter, never a credential.
  Reference            TEXT NOT NULL UNIQUE,
  Status               TEXT NOT NULL DEFAULT 'Awaiting_Deposit'
                        CHECK (Status IN ('Awaiting_Deposit','Received','Released')),
  Received_By          INTEGER NULL REFERENCES users(User_ID),
  Received_At          TEXT NULL,
  Receive_Note         TEXT NULL,
  -- Identity is checked in person against a university ID; we record THAT it happened,
  -- by whom and when. No photograph or ID number is uploaded or stored.
  Identity_Verified_By INTEGER NULL REFERENCES users(User_ID),
  Identity_Verified_At TEXT NULL,
  Released_By          INTEGER NULL REFERENCES users(User_ID),
  Released_At          TEXT NULL,
  Release_Note         TEXT NULL,
  Created_At           TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- A release is only recordable for an item security actually holds, and only after an
  -- officer has checked identity in person. The database refuses the invalid combination
  -- even if a future caller forgets to.
  CHECK (Status <> 'Released' OR (Received_At IS NOT NULL AND Identity_Verified_At IS NOT NULL AND Released_At IS NOT NULL)),
  CHECK (Status = 'Awaiting_Deposit' OR Received_At IS NOT NULL)
);
CREATE INDEX idx_cus_status ON custody (Status);
CREATE INDEX idx_cus_ref    ON custody (Reference);

-- Append-only audit trail: nothing in the application updates or deletes a row here, so
-- a completed handover's history cannot be edited through the app.
CREATE TABLE custody_events (
  Event_ID    INTEGER PRIMARY KEY AUTOINCREMENT,
  Custody_ID  INTEGER NOT NULL REFERENCES custody(Custody_ID) ON DELETE CASCADE,
  From_Status TEXT NULL,
  To_Status   TEXT NOT NULL,
  Action      TEXT NOT NULL,
  Actor_ID    INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL,
  Note        TEXT NULL,
  Created_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_cev_custody ON custody_events (Custody_ID, Created_At);

-- In-app only: no e-mail, no SMS, no external service. The message is stored as a
-- translation KEY plus parameters rather than finished text, so a notification written
-- while the reader was using English still appears in Arabic if they switch.
CREATE TABLE notifications (
  Notification_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  User_ID     INTEGER NOT NULL REFERENCES users(User_ID) ON DELETE CASCADE,
  Kind        TEXT NOT NULL,
  Body_Key    TEXT NOT NULL,
  Params      TEXT NULL,
  Link_Route  TEXT NULL,
  Link_Params TEXT NULL,
  Is_Read     INTEGER NOT NULL DEFAULT 0,
  Created_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_ntf_user ON notifications (User_ID, Is_Read, Created_At);

-- Administrator-editable values that must not be hard-coded, principally the name of the
-- Campus Security office and the collection instructions shown to students.
CREATE TABLE settings (
  Setting_Key TEXT PRIMARY KEY,
  Setting_Val TEXT NOT NULL,
  Updated_By  INTEGER NULL REFERENCES users(User_ID) ON DELETE SET NULL,
  Updated_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);


-- ============================================================================
-- INTERACTIVE REPORT RESPONSES  (FR-29 … FR-34)
-- ============================================================================
-- A report stopped being a notice board and became something people answer. Two
-- directions, one table:
--
--   a LOST report  -> somebody says "I may have found it"   (Kind = 'Found_It')
--   a FOUND report -> somebody says "this might be mine"    (Kind = 'Mine')
--
-- WHAT IS DELIBERATELY NOT HERE: the secret ownership clue. It stays in
-- found_item_security, exactly where blind matching already looks for it, so there is
-- one place a clue can live and the verification rule is untouched. A 'Found_It'
-- response therefore always links to a Found report — an existing one the finder picks,
-- or one created from the response in the same transaction — and the clue goes there.

-- Uploaded images, stored ONCE and referenced from wherever they are needed.
-- When a verified response is delivered into the private conversation as its first
-- message, the message points at this same row: the file is not copied, and there is no
-- second copy to fall out of step with the first or to be missed by a deletion.
CREATE TABLE attachments (
  Attachment_ID INTEGER PRIMARY KEY AUTOINCREMENT,
  Uploader_ID   INTEGER NOT NULL REFERENCES users(User_ID),
  -- A random name under the protected upload directory, outside the web root. The
  -- original filename is never used: it is attacker-controlled and often personal.
  File_Path     TEXT NOT NULL,
  Mime_Type     TEXT NOT NULL,
  Byte_Size     INTEGER NOT NULL,
  Width         INTEGER NOT NULL,
  Height        INTEGER NOT NULL,
  Created_At    TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_att_uploader ON attachments (Uploader_ID);

CREATE TABLE report_responses (
  Response_ID   INTEGER PRIMARY KEY AUTOINCREMENT,
  Report_ID     INTEGER NOT NULL REFERENCES reports(Report_ID) ON DELETE CASCADE,
  Responder_ID  INTEGER NOT NULL REFERENCES users(User_ID),
  Kind          TEXT NOT NULL CHECK (Kind IN ('Found_It','Mine')),
  Status        TEXT NOT NULL DEFAULT 'New' CHECK (Status IN
                 ('New','Awaiting_Verification','Verification_In_Progress',
                  'Verified','Rejected','Dismissed','Cancelled')),
  -- The responder's private message. The report owner does NOT see it before ownership
  -- is verified: until then they get a system-written summary instead (see
  -- ResponseService::safeSummary). After verification it becomes the first message of
  -- the private conversation.
  Message       TEXT NULL,
  Attachment_ID INTEGER NULL REFERENCES attachments(Attachment_ID),
  -- Where and when a finder says they found it. Only meaningful for 'Found_It'.
  Found_Location_ID INTEGER NULL REFERENCES locations(Location_ID),
  Found_On      TEXT NULL,
  -- The responder's own report on the other side of the pair, when they have one.
  Linked_Report_ID INTEGER NULL REFERENCES reports(Report_ID),
  -- Set once a response turns into a real ownership claim. From here the EXISTING
  -- machinery takes over unchanged: blind matching, the conversation, the custody case.
  Match_ID      INTEGER NULL REFERENCES matches_(Match_ID),
  Created_At    TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Updated_At    TEXT NULL,
  -- One response per person per report: a second attempt updates the first rather than
  -- producing a queue of duplicates for the owner to wade through.
  UNIQUE (Report_ID, Responder_ID)
);
CREATE INDEX idx_resp_report ON report_responses (Report_ID, Status);
CREATE INDEX idx_resp_user   ON report_responses (Responder_ID);

CREATE TABLE abuse_reports (
  Abuse_ID    INTEGER PRIMARY KEY AUTOINCREMENT,
  Reporter_ID INTEGER NOT NULL REFERENCES users(User_ID),
  Response_ID INTEGER NULL REFERENCES report_responses(Response_ID) ON DELETE CASCADE,
  Message_ID  INTEGER NULL REFERENCES messages(Message_ID) ON DELETE CASCADE,
  Reason      TEXT NOT NULL,
  Status      TEXT NOT NULL DEFAULT 'Open'
               CHECK (Status IN ('Open','Reviewed','Dismissed','Actioned')),
  Reviewed_By INTEGER NULL REFERENCES users(User_ID),
  Reviewed_At TEXT NULL,
  Review_Note TEXT NULL,
  Created_At  TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- A report of abuse has to be about something.
  CHECK (Response_ID IS NOT NULL OR Message_ID IS NOT NULL)
);
CREATE INDEX idx_abuse_status ON abuse_reports (Status, Created_At);
