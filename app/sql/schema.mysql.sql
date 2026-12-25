-- ============================================================================
--  Campus Lost & Found Management System — MySQL schema (MySQL 8.0+, InnoDB)
--  Derived from the corrected Table 5.2 (Phase 1). 3NF. utf8mb4.
--  Run:  mysql -u <user> -p <database> < schema.mysql.sql
--
--  The database must be SELECTED on the command line; this script deliberately does not
--  contain CREATE DATABASE / USE. Hard-coding the name made the script ignore whichever
--  database it was pointed at (it always populated 'campus_lost_found'), and on shared or
--  university hosting the database is pre-created for you and CREATE DATABASE is denied.
--  To create it locally first:  mysql -u root -p < create_database.sql
-- ============================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Children first. The four tables of the supervised handover are dropped here too:
-- leaving them out meant that re-running this file against a database it had already
-- built failed with "table already exists", which is exactly what the MySQL test run does
-- on every invocation.
DROP TABLE IF EXISTS abuse_reports;
DROP TABLE IF EXISTS report_responses;
DROP TABLE IF EXISTS attachments;
DROP TABLE IF EXISTS custody_events;
DROP TABLE IF EXISTS custody;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS settings;
DROP TABLE IF EXISTS activity_log;
DROP TABLE IF EXISTS disputes;
DROP TABLE IF EXISTS confirmations;
DROP TABLE IF EXISTS handover_attempts;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS conversations;
DROP TABLE IF EXISTS matches_;
DROP TABLE IF EXISTS found_item_security;
DROP TABLE IF EXISTS report_images;
DROP TABLE IF EXISTS reports;
DROP TABLE IF EXISTS locations;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS email_verifications;
DROP TABLE IF EXISTS users;

-- 1. USERS -------------------------------------------------------------------
CREATE TABLE users (
  User_ID          INT AUTO_INCREMENT PRIMARY KEY,
  Full_Name        VARCHAR(100) NOT NULL,
  Email            VARCHAR(150) NOT NULL UNIQUE,
  Password_Hash    VARCHAR(255) NOT NULL,
  -- 'Security' is a MEU Campus Security officer. It is granted only by an administrator
  -- (admin_ctl.php); Auth::register() can never produce it, so nobody can sign themselves
  -- up as an officer. An officer is NOT an administrator: the role carries exactly the
  -- custody powers in src/services/CustodyService.php and nothing else.
  Role             ENUM('Student','Staff','Security','Admin') NOT NULL DEFAULT 'Student',
  Account_Status   ENUM('Pending','Active','Suspended') NOT NULL DEFAULT 'Pending',
  Email_Verified_At DATETIME NULL,
  Created_At       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. EMAIL_VERIFICATIONS -----------------------------------------------------
CREATE TABLE email_verifications (
  Verification_ID  INT AUTO_INCREMENT PRIMARY KEY,
  User_ID          INT NOT NULL,
  Token_Hash       VARCHAR(255) NOT NULL,
  Expires_At       DATETIME NOT NULL,
  Verified_At      DATETIME NULL,
  Created_At       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ev_user FOREIGN KEY (User_ID) REFERENCES users(User_ID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. CATEGORIES --------------------------------------------------------------
CREATE TABLE categories (
  Category_ID  INT AUTO_INCREMENT PRIMARY KEY,
  Name         VARCHAR(50) NOT NULL UNIQUE,
  -- Arabic display name. The interface is bilingual (English / Arabic); the English
  -- column stays the identifying value and this one is shown when the visitor has
  -- chosen Arabic. NULL means "no translation yet", and the English name is shown.
  Name_Ar      VARCHAR(50) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. LOCATIONS ---------------------------------------------------------------
CREATE TABLE locations (
  Location_ID     INT AUTO_INCREMENT PRIMARY KEY,
  Name            VARCHAR(100) NOT NULL UNIQUE,
  Campus_Area     VARCHAR(100) NOT NULL,
  -- Arabic display names; see the note on categories.Name_Ar.
  Name_Ar         VARCHAR(100) NULL,
  Campus_Area_Ar  VARCHAR(100) NULL,
  -- A stable identifier for the place itself, independent of the auto-increment number
  -- this installation happened to assign: 'BLD_M1' means the same building on every
  -- install, while Location_ID 11 does not. tools/migrate.php matches on this
  -- column, which is what makes re-running the migration update in place instead of
  -- inserting a second copy. The single source of truth is src/search/locations.php.
  Code            VARCHAR(32) NULL UNIQUE,
  -- Whether the place may be chosen for a NEW report. A location that is retired is
  -- marked inactive rather than deleted: reports filed against it keep a valid foreign
  -- key and still display their real location, and the historical record stays honest.
  Is_Active       TINYINT(1) NOT NULL DEFAULT 1,
  INDEX idx_loc_active (Is_Active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. REPORTS -----------------------------------------------------------------
CREATE TABLE reports (
  Report_ID    INT AUTO_INCREMENT PRIMARY KEY,
  User_ID      INT NOT NULL,
  Category_ID  INT NOT NULL,
  Location_ID  INT NOT NULL,
  Report_Type  ENUM('Lost','Found') NOT NULL,
  Title        VARCHAR(150) NOT NULL,
  Description  TEXT NOT NULL,
  Status       ENUM('Active','Matched','Completed','Closed') NOT NULL DEFAULT 'Active',
  -- Precomputed normalised copy of Title + Description, used only by the keyword
  -- search (see src/search/SearchEngine.php). It holds nothing that is not already
  -- shown to every signed-in user on the report page: the secret ownership clue in
  -- FOUND_ITEM_SECURITY is never written here. Nullable, because the search falls back
  -- to normalising on the fly for any row that has not been indexed yet, so the
  -- application is never in a broken state. Rebuild with tools/rebuild_search_index.php.
  Search_Text  TEXT NULL,
  Created_At   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_rep_user FOREIGN KEY (User_ID)     REFERENCES users(User_ID),
  CONSTRAINT fk_rep_cat  FOREIGN KEY (Category_ID) REFERENCES categories(Category_ID),
  CONSTRAINT fk_rep_loc  FOREIGN KEY (Location_ID) REFERENCES locations(Location_ID),
  -- No index on Search_Text, deliberately. The keyword search matches words anywhere
  -- inside the text, which in SQL is LIKE '%word%' — a leading wildcard that no
  -- B-tree index can serve, so an index there would cost writes and disk and buy
  -- nothing. The index below is the one that matters: it serves the type, category,
  -- location and status filters, which is what narrows the candidate set before the
  -- ranking runs in PHP.
  INDEX idx_rep_search (Report_Type, Category_ID, Location_ID, Status),
  INDEX idx_rep_user (User_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. REPORT_IMAGES -----------------------------------------------------------
CREATE TABLE report_images (
  Image_ID     INT AUTO_INCREMENT PRIMARY KEY,
  Report_ID    INT NOT NULL,
  File_Path    VARCHAR(255) NOT NULL,
  Is_Protected TINYINT(1) NOT NULL DEFAULT 0,
  Uploaded_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_img_report FOREIGN KEY (Report_ID) REFERENCES reports(Report_ID) ON DELETE CASCADE,
  INDEX idx_img_report (Report_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. FOUND_ITEM_SECURITY (1:1 with a Found report) ---------------------------
CREATE TABLE found_item_security (
  Report_ID    INT PRIMARY KEY,
  Secret_Clue  VARCHAR(255) NOT NULL,
  Clue_Prompt  VARCHAR(150) NULL,
  CONSTRAINT fk_fsec_report FOREIGN KEY (Report_ID) REFERENCES reports(Report_ID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. MATCHES (a claim; table named matches_ because MATCH is reserved) --------
CREATE TABLE matches_ (
  Match_ID        INT AUTO_INCREMENT PRIMARY KEY,
  Found_Report_ID INT NOT NULL,
  Claimant_ID     INT NOT NULL,
  Lost_Report_ID  INT NULL,
  Status          ENUM('Pending','Verified','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
  Attempt_Count   INT NOT NULL DEFAULT 0,
  Created_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Verified_At     DATETIME NULL,
  -- derived column: non-NULL only while Verified -> UNIQUE => one verified claim per found item
  Verified_Found_Report_ID INT
      GENERATED ALWAYS AS (IF(Status='Verified', Found_Report_ID, NULL)) STORED,
  CONSTRAINT fk_m_found FOREIGN KEY (Found_Report_ID) REFERENCES reports(Report_ID),
  CONSTRAINT fk_m_claimant FOREIGN KEY (Claimant_ID)  REFERENCES users(User_ID),
  CONSTRAINT fk_m_lost  FOREIGN KEY (Lost_Report_ID)  REFERENCES reports(Report_ID),
  CONSTRAINT uq_claim_once UNIQUE (Found_Report_ID, Claimant_ID),
  CONSTRAINT uq_one_verified UNIQUE (Verified_Found_Report_ID),
  INDEX idx_m_found (Found_Report_ID),
  INDEX idx_m_claimant (Claimant_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. CONVERSATIONS (one per verified match) ----------------------------------
CREATE TABLE conversations (
  Conversation_ID INT AUTO_INCREMENT PRIMARY KEY,
  Match_ID        INT NOT NULL UNIQUE,
  Created_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_conv_match FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. MESSAGES ---------------------------------------------------------------
CREATE TABLE messages (
  Message_ID      INT AUTO_INCREMENT PRIMARY KEY,
  Conversation_ID INT NOT NULL,
  Sender_ID       INT NOT NULL,
  -- May be '' when the message is an image on its own. "text OR attachment" is enforced
  -- in ChatService rather than by a CHECK, to match the SQLite schema, where adding a
  -- CHECK to an existing table would mean rebuilding `messages` on a live installation.
  Message_Text    TEXT NOT NULL,
  Attachment_ID   BIGINT NULL,
  Sent_At         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Is_Read         TINYINT(1) NOT NULL DEFAULT 0,
  CONSTRAINT fk_msg_conv   FOREIGN KEY (Conversation_ID) REFERENCES conversations(Conversation_ID) ON DELETE CASCADE,
  CONSTRAINT fk_msg_sender FOREIGN KEY (Sender_ID)       REFERENCES users(User_ID),
  INDEX idx_msg_conv (Conversation_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. HANDOVER_ATTEMPTS ------------------------------------------------------
CREATE TABLE handover_attempts (
  Attempt_ID         INT AUTO_INCREMENT PRIMARY KEY,
  Match_ID           INT NOT NULL,
  Attempt_No         INT NOT NULL DEFAULT 1,
  Status             ENUM('Awaiting_First','Awaiting_Second','Completed','Expired') NOT NULL DEFAULT 'Awaiting_First',
  First_Confirmed_At DATETIME NULL,
  Completed_At       DATETIME NULL,
  Created_At         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ha_match FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID) ON DELETE CASCADE,
  CONSTRAINT uq_attempt_no UNIQUE (Match_ID, Attempt_No),
  INDEX idx_ha_match (Match_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. CONFIRMATIONS (one per participant per attempt) ------------------------
CREATE TABLE confirmations (
  Confirmation_ID INT AUTO_INCREMENT PRIMARY KEY,
  Attempt_ID      INT NOT NULL,
  User_ID         INT NOT NULL,
  Confirmed_At    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cf_attempt FOREIGN KEY (Attempt_ID) REFERENCES handover_attempts(Attempt_ID) ON DELETE CASCADE,
  CONSTRAINT fk_cf_user    FOREIGN KEY (User_ID)    REFERENCES users(User_ID),
  CONSTRAINT uq_one_conf UNIQUE (Attempt_ID, User_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. DISPUTES ---------------------------------------------------------------
CREATE TABLE disputes (
  Dispute_ID        INT AUTO_INCREMENT PRIMARY KEY,
  Match_ID          INT NULL,
  Report_ID         INT NULL,
  Raised_By_User_ID INT NOT NULL,
  Assigned_Admin_ID INT NULL,
  Description       TEXT NOT NULL,
  Status            ENUM('Open','Under_Review','Resolved','Dismissed') NOT NULL DEFAULT 'Open',
  Resolution_Note   TEXT NULL,
  Created_At        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Resolved_At       DATETIME NULL,
  CONSTRAINT fk_dsp_match  FOREIGN KEY (Match_ID)          REFERENCES matches_(Match_ID),
  CONSTRAINT fk_dsp_report FOREIGN KEY (Report_ID)         REFERENCES reports(Report_ID),
  CONSTRAINT fk_dsp_raiser FOREIGN KEY (Raised_By_User_ID) REFERENCES users(User_ID),
  CONSTRAINT fk_dsp_admin  FOREIGN KEY (Assigned_Admin_ID) REFERENCES users(User_ID),
  CONSTRAINT chk_dsp_subject CHECK (Match_ID IS NOT NULL OR Report_ID IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. ACTIVITY_LOG -----------------------------------------------------------
CREATE TABLE activity_log (
  Log_ID      BIGINT AUTO_INCREMENT PRIMARY KEY,
  User_ID     INT NULL,
  Action      VARCHAR(100) NOT NULL,
  Entity_Type VARCHAR(50) NULL,
  Entity_ID   INT NULL,
  Details     VARCHAR(255) NULL,
  Created_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_user FOREIGN KEY (User_ID) REFERENCES users(User_ID) ON DELETE SET NULL,
  INDEX idx_log_created (Created_At)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 15-17. SUPERVISED HANDOVER THROUGH MEU CAMPUS SECURITY
-- ============================================================================
-- Why these tables exist, and why they are SEPARATE from the ones above.
--
-- A return now passes through four independent facts, and conflating any two of them
-- would make an invalid state representable:
--
--   reports.Status            what the listing is          Active/Matched/Completed/Closed
--   matches_.Status           who proved ownership         Pending/Verified/Rejected/Cancelled
--   custody.Status            where the ITEM physically is Awaiting_Deposit/Received/Released
--   handover_attempts.Status  who has confirmed            Awaiting_First/.../Completed/Expired
--
-- The nine stages the user sees are DERIVED from those four by
-- CustodyService::stage(); they are not stored, so there is no second copy of the truth
-- to fall out of step. "Received by Security" and "Ready for Collection" are deliberately
-- the SAME custody state: an item held by security is by definition collectable, and a
-- separate stored state would be a duplicate that could disagree with itself.

-- 15. CUSTODY ----------------------------------------------------------------
-- One row per verified match: the physical whereabouts of the item.
CREATE TABLE custody (
  Custody_ID       INT AUTO_INCREMENT PRIMARY KEY,
  Match_ID         INT NOT NULL UNIQUE,
  -- Human reference, e.g. MEU-LF-2026-000123. Shown to the two participants and to
  -- Campus Security so an officer can find the case quickly at the counter. It is an
  -- INDEX, never a credential: every action still checks the acting user's role and the
  -- claimant's verified identity, so knowing a reference proves nothing.
  Reference        VARCHAR(32) NOT NULL UNIQUE,
  Status           ENUM('Awaiting_Deposit','Received','Released') NOT NULL DEFAULT 'Awaiting_Deposit',
  Received_By      INT NULL,
  Received_At      DATETIME NULL,
  Receive_Note     VARCHAR(255) NULL,
  -- Identity is checked in person against a university ID. We record THAT it was checked,
  -- by whom and when. No photograph or ID number is uploaded or stored.
  Identity_Verified_By INT NULL,
  Identity_Verified_At DATETIME NULL,
  Released_By      INT NULL,
  Released_At      DATETIME NULL,
  Release_Note     VARCHAR(255) NULL,
  Created_At       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cus_match    FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID) ON DELETE CASCADE,
  CONSTRAINT fk_cus_recv     FOREIGN KEY (Received_By) REFERENCES users(User_ID),
  CONSTRAINT fk_cus_idv      FOREIGN KEY (Identity_Verified_By) REFERENCES users(User_ID),
  CONSTRAINT fk_cus_rel      FOREIGN KEY (Released_By) REFERENCES users(User_ID),
  -- A release can only be recorded for an item security is actually holding, and only
  -- after an officer has checked the claimant's identity in person. The database refuses
  -- the invalid combination even if a future caller forgets to.
  CONSTRAINT chk_cus_release CHECK (
    Status <> 'Released' OR (Received_At IS NOT NULL AND Identity_Verified_At IS NOT NULL AND Released_At IS NOT NULL)
  ),
  CONSTRAINT chk_cus_receive CHECK (Status = 'Awaiting_Deposit' OR Received_At IS NOT NULL),
  INDEX idx_cus_status (Status),
  INDEX idx_cus_ref (Reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. CUSTODY_EVENTS ---------------------------------------------------------
-- Append-only audit trail. Nothing in the application updates or deletes a row here;
-- a completed handover's history is therefore not editable by anyone through the app.
CREATE TABLE custody_events (
  Event_ID    BIGINT AUTO_INCREMENT PRIMARY KEY,
  Custody_ID  INT NOT NULL,
  From_Status VARCHAR(32) NULL,
  To_Status   VARCHAR(32) NOT NULL,
  Action      VARCHAR(50) NOT NULL,
  Actor_ID    INT NULL,
  Note        VARCHAR(255) NULL,
  Created_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cev_custody FOREIGN KEY (Custody_ID) REFERENCES custody(Custody_ID) ON DELETE CASCADE,
  CONSTRAINT fk_cev_actor   FOREIGN KEY (Actor_ID) REFERENCES users(User_ID) ON DELETE SET NULL,
  INDEX idx_cev_custody (Custody_ID, Created_At)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. NOTIFICATIONS ----------------------------------------------------------
-- In-app only: no e-mail, no SMS, no external service, so the core workflow works on a
-- laptop with no internet. The message is stored as a translation KEY plus parameters
-- rather than as finished text, so a notification written while the reader was using
-- English still appears in Arabic if they switch (and vice versa).
CREATE TABLE notifications (
  Notification_ID BIGINT AUTO_INCREMENT PRIMARY KEY,
  User_ID     INT NOT NULL,
  Kind        VARCHAR(50) NOT NULL,
  Body_Key    VARCHAR(100) NOT NULL,
  Params      VARCHAR(500) NULL,
  Link_Route  VARCHAR(50) NULL,
  Link_Params VARCHAR(255) NULL,
  Is_Read     TINYINT(1) NOT NULL DEFAULT 0,
  Created_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ntf_user FOREIGN KEY (User_ID) REFERENCES users(User_ID) ON DELETE CASCADE,
  INDEX idx_ntf_user (User_ID, Is_Read, Created_At)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. SETTINGS ---------------------------------------------------------------
-- Administrator-editable values that must not be hard-coded, principally the name of
-- the Campus Security office and the collection instructions shown to students.
CREATE TABLE settings (
  Setting_Key VARCHAR(64) NOT NULL PRIMARY KEY,
  Setting_Val VARCHAR(500) NOT NULL,
  Updated_By  INT NULL,
  Updated_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_set_user FOREIGN KEY (Updated_By) REFERENCES users(User_ID) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================================
-- 19-21. INTERACTIVE REPORT RESPONSES  (FR-29 … FR-34)  — mirrors schema.sqlite.sql
-- ============================================================================
-- A LOST report can be answered with "I may have found it" and a FOUND report with
-- "this might be mine". Both are rows of report_responses. The secret ownership clue is
-- deliberately NOT stored here: it stays in found_item_security where blind matching
-- already looks for it, so the verification rule is untouched and a clue has one home.

-- 19. ATTACHMENTS ------------------------------------------------------------
-- Uploaded images, stored ONCE. When a verified response becomes the first message of
-- the private conversation the message points at this same row; the file is not copied.
CREATE TABLE attachments (
  Attachment_ID BIGINT AUTO_INCREMENT PRIMARY KEY,
  Uploader_ID   INT NOT NULL,
  File_Path     VARCHAR(255) NOT NULL,
  Mime_Type     VARCHAR(50) NOT NULL,
  Byte_Size     INT NOT NULL,
  Width         INT NOT NULL,
  Height        INT NOT NULL,
  Created_At    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_att_user FOREIGN KEY (Uploader_ID) REFERENCES users(User_ID),
  INDEX idx_att_uploader (Uploader_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. REPORT_RESPONSES -------------------------------------------------------
CREATE TABLE report_responses (
  Response_ID   BIGINT AUTO_INCREMENT PRIMARY KEY,
  Report_ID     INT NOT NULL,
  Responder_ID  INT NOT NULL,
  Kind          ENUM('Found_It','Mine') NOT NULL,
  Status        ENUM('New','Awaiting_Verification','Verification_In_Progress',
                     'Verified','Rejected','Dismissed','Cancelled') NOT NULL DEFAULT 'New',
  -- The owner does NOT see this before ownership is verified; until then they get a
  -- system-written summary. Afterwards it becomes the conversation's first message.
  Message       TEXT NULL,
  Attachment_ID BIGINT NULL,
  Found_Location_ID INT NULL,
  Found_On      DATE NULL,
  Linked_Report_ID INT NULL,
  Match_ID      INT NULL,
  Created_At    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  Updated_At    DATETIME NULL,
  CONSTRAINT fk_resp_report FOREIGN KEY (Report_ID) REFERENCES reports(Report_ID) ON DELETE CASCADE,
  CONSTRAINT fk_resp_user   FOREIGN KEY (Responder_ID) REFERENCES users(User_ID),
  CONSTRAINT fk_resp_att    FOREIGN KEY (Attachment_ID) REFERENCES attachments(Attachment_ID),
  CONSTRAINT fk_resp_loc    FOREIGN KEY (Found_Location_ID) REFERENCES locations(Location_ID),
  CONSTRAINT fk_resp_linked FOREIGN KEY (Linked_Report_ID) REFERENCES reports(Report_ID),
  CONSTRAINT fk_resp_match  FOREIGN KEY (Match_ID) REFERENCES matches_(Match_ID),
  -- One response per person per report.
  UNIQUE KEY uq_resp_one (Report_ID, Responder_ID),
  INDEX idx_resp_report (Report_ID, Status),
  INDEX idx_resp_user (Responder_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. ABUSE_REPORTS ----------------------------------------------------------
CREATE TABLE abuse_reports (
  Abuse_ID    BIGINT AUTO_INCREMENT PRIMARY KEY,
  Reporter_ID INT NOT NULL,
  Response_ID BIGINT NULL,
  Message_ID  INT NULL,
  Reason      VARCHAR(1000) NOT NULL,
  Status      ENUM('Open','Reviewed','Dismissed','Actioned') NOT NULL DEFAULT 'Open',
  Reviewed_By INT NULL,
  Reviewed_At DATETIME NULL,
  Review_Note VARCHAR(500) NULL,
  Created_At  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_abuse_user   FOREIGN KEY (Reporter_ID) REFERENCES users(User_ID),
  CONSTRAINT fk_abuse_resp   FOREIGN KEY (Response_ID) REFERENCES report_responses(Response_ID) ON DELETE CASCADE,
  CONSTRAINT fk_abuse_msg    FOREIGN KEY (Message_ID) REFERENCES messages(Message_ID) ON DELETE CASCADE,
  CONSTRAINT fk_abuse_review FOREIGN KEY (Reviewed_By) REFERENCES users(User_ID),
  CONSTRAINT chk_abuse_subject CHECK (Response_ID IS NOT NULL OR Message_ID IS NOT NULL),
  INDEX idx_abuse_status (Status, Created_At)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- messages.Attachment_ID could not carry its foreign key inline: `messages` is created
-- long before `attachments` exists. Declared here instead, where both tables are present.
ALTER TABLE messages
  ADD CONSTRAINT fk_msg_att FOREIGN KEY (Attachment_ID) REFERENCES attachments(Attachment_ID);

SET FOREIGN_KEY_CHECKS = 1;
-- End of schema.
