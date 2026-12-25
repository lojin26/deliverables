-- ============================================================================
--  Campus Lost & Found — seed / demo data (portable: MySQL + SQLite).
--  All demo accounts use password:  Passw0rd!
--  Demo email domain: @meu.edu.jo  (change via MEU_EMAIL_DOMAINS for live use).
--
--  Run:  mysql -u <user> -p <database> < seed.sql
-- ============================================================================

-- Tell MySQL that this file is UTF-8 before inserting anything.
--
-- This file contains Arabic category and campus-location names, and the `mysql`
-- client's default character set is often latin1. Without this, every Arabic
-- character is double-encoded on INSERT: it looks correct when read back by the same
-- mis-configured client, but comes out as mojibake ("Ø¥Ù„ÙƒØª…") through PDO,
-- so the fault is invisible until the application displays it.
--
-- The form below is a MySQL version-conditional comment: MySQL 4.1 and later execute
-- what is inside it, while SQLite — and any other engine — sees an ordinary /* */
-- comment and skips it. That keeps this one seed file portable across both engines,
-- which is the whole point of the file. A plain `SET NAMES utf8mb4;` would make SQLite
-- fail with "near SET: syntax error".
--
-- The schema file sets this for its own session; a separate `mysql` invocation for the
-- seed needs its own.
/*!40101 SET NAMES utf8mb4 */;

-- Categories ----------------------------------------------------------------
INSERT INTO categories (Category_ID, Name, Name_Ar) VALUES
 (1,'Electronics','إلكترونيات'),
 (2,'Cards & IDs','بطاقات وهويات'),
 (3,'Keys','مفاتيح'),
 (4,'Bags','حقائب'),
 (5,'Books','كتب'),
 (6,'Clothing','ملابس'),
 (7,'Accessories','إكسسوارات'),
 (8,'Other','أخرى');

-- Locations -----------------------------------------------------------------
-- The 16 real MEU reporting locations, supplied by the project owner.
-- GENERATED FROM src/search/locations.php — that file is the single source of truth, and
-- tests/test_locations.php fails if these rows and that file ever disagree. Edit the PHP
-- file and re-run tools/migrate.php; do not hand-edit these rows.
--
-- Campus_Area is the neutral value 'MEU Campus' for every row. Grouping the sixteen into
-- areas (academic block, entrances, services) would mean inventing a campus layout nobody
-- supplied, so the column carries no invented detail. See the assumptions list in
-- phase3-verification/docs/campus-security-guide.md.
INSERT INTO locations (Location_ID, Name, Campus_Area, Name_Ar, Campus_Area_Ar, Code, Is_Active) VALUES
 (1,'Central Library','MEU Campus','المكتبة المركزية','الحرم الجامعي','LIB_CENTRAL',1),
 (2,'Building A','MEU Campus','مبنى A','الحرم الجامعي','BLD_A',1),
 (3,'Building B','MEU Campus','مبنى B','الحرم الجامعي','BLD_B',1),
 (4,'Building C','MEU Campus','مبنى C','الحرم الجامعي','BLD_C',1),
 (5,'Building D','MEU Campus','مبنى D','الحرم الجامعي','BLD_D',1),
 (6,'Building E','MEU Campus','مبنى E','الحرم الجامعي','BLD_E',1),
 (7,'Building F','MEU Campus','مبنى F','الحرم الجامعي','BLD_F',1),
 (8,'Building G','MEU Campus','مبنى G','الحرم الجامعي','BLD_G',1),
 (9,'Building H','MEU Campus','مبنى H','الحرم الجامعي','BLD_H',1),
 (10,'Building M1','MEU Campus','مبنى M1','الحرم الجامعي','BLD_M1',1),
 (11,'Building M2','MEU Campus','مبنى M2','الحرم الجامعي','BLD_M2',1),
 (12,'Building N','MEU Campus','مبنى N','الحرم الجامعي','BLD_N',1),
 (13,'Central Cafeteria','MEU Campus','الكافتيريا المركزية','الحرم الجامعي','CAF_CENTRAL',1),
 (14,'Bus Operations Building','MEU Campus','مبنى حركة الباصات','الحرم الجامعي','BUS_OPS',1),
 (15,'Gate 1','MEU Campus','البوابة 1','الحرم الجامعي','GATE_1',1),
 (16,'Gate 2','MEU Campus','البوابة 2','الحرم الجامعي','GATE_2',1);

-- Users (password = Passw0rd!) ----------------------------------------------
INSERT INTO users (User_ID, Full_Name, Email, Password_Hash, Role, Account_Status, Email_Verified_At) VALUES
 (1,  'System Administrator','admin@meu.edu.jo',   '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Admin',  'Active','2026-01-01 09:00:00'),
 (101,'Lina Ahmad',          'lina.a@meu.edu.jo',  '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Student','Active','2026-01-01 09:00:00'),
 (102,'Omar Bassam',         'omar.b@meu.edu.jo',  '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Student','Active','2026-01-01 09:00:00'),
 (103,'Sara Chamoun',        'sara.c@meu.edu.jo',  '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Student','Active','2026-01-01 09:00:00'),
 (104,'Dalia Faris',         'dalia.f@meu.edu.jo', '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Staff',  'Active','2026-01-01 09:00:00'),
 (105,'Noor Elias',          'noor.e@meu.edu.jo',  '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Student','Active','2026-01-01 09:00:00'),
 (106,'Yousef Ghanem',       'yousef.g@meu.edu.jo','$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Student','Active','2026-01-01 09:00:00'),
 -- MEU Campus Security officers. The role is granted here (and by an administrator in the
 -- running system) and can never be obtained through public registration.
 (201,'Khaled Mansour',      'khaled.m@meu.edu.jo','$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Security','Active','2026-01-01 09:00:00'),
 (202,'Rania Haddad',        'rania.h@meu.edu.jo', '$2y$10$OTdV/MMBpsLolNsqQ/W/3eNUraO9Ar2OEt1BgUQM9xovyqTBU4YkO','Security','Active','2026-01-01 09:00:00');

-- Reports (24: mix of Lost/Found across categories & locations) --------------
-- Found reports carry a protected secret clue in found_item_security.
INSERT INTO reports (Report_ID, User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status) VALUES
 (501,101,3,1,'Lost','Lost keychain','A small keychain lost near the Central Library on Sunday.','Active'),
 (502,102,3,1,'Found','Found keychain','A keychain found on a desk in the Central Library.','Active'),
 (503,103,1,13,'Found','Found earphones case','A wireless earphones case found in the Central Cafeteria.','Active'),
 (504,105,1,2,'Lost','Lost calculator','Scientific calculator lost after a lecture in Building A.','Active'),
 (505,106,2,15,'Found','Found student ID card','A university ID card found near Gate 1.','Active'),
 (506,101,4,12,'Lost','Lost backpack','Grey backpack lost at Building N.','Active'),
 (507,104,5,1,'Found','Found textbook','A programming textbook left in the Central Library.','Active'),
 (508,102,7,13,'Found','Found wristwatch','A wristwatch found on a Central Cafeteria table.','Active'),
 (509,103,1,4,'Lost','Lost USB drive','A USB flash drive lost in Building C.','Active'),
 (510,105,6,8,'Found','Found hoodie','A hoodie left in the Building G changing area.','Active'),
 (511,106,1,14,'Found','Found car key fob','A car key fob found at the Bus Operations Building.','Active'),
 (512,101,8,16,'Lost','Lost umbrella','A compact umbrella lost near Gate 2.','Active'),
 (513,104,2,16,'Found','Found library card','A library card found near Gate 2.','Active'),
 (514,102,1,1,'Lost','Lost laptop charger','A laptop charger lost in the Central Library.','Active'),
 (515,103,7,12,'Found','Found eyeglasses','A pair of eyeglasses found at Building N.','Active'),
 (516,105,3,15,'Lost','Lost house keys','A set of house keys lost near Gate 1.','Active'),
 (517,106,4,2,'Found','Found tote bag','A tote bag found in Building A.','Active'),
 (518,101,1,1,'Found','Found power bank','A power bank found in the Central Library.','Active'),
 (519,104,5,2,'Lost','Lost notebook','A handwritten notebook lost in Building A.','Active'),
 (520,102,6,8,'Found','Found sports cap','A sports cap found at Building G.','Active'),
 (521,103,2,13,'Lost','Lost bus pass','A monthly bus pass lost in the Central Cafeteria.','Active'),
 (522,105,7,4,'Found','Found bracelet','A bracelet found in Building C.','Active'),
 (523,106,8,14,'Lost','Lost water bottle','A metal water bottle lost at the Bus Operations Building.','Active'),
 (524,104,1,12,'Found','Found tablet stylus','A tablet stylus found at Building N.','Active');

-- Protected clues for the Found reports (never shown publicly) ----------------
INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES
 (502,'blue leather keychain with a dolphin',        'Describe the colour, material and the charm.'),
 (503,'white case with a small scratch on the lid',  'Describe the colour and any marks.'),
 (505,'student id number ending 4821',               'What are the last four digits of the ID number?'),
 (507,'green cover, name written inside the front',  'What colour is the cover and what is inside?'),
 (508,'brown strap, date window at the 3 position',  'Describe the strap and the dial.'),
 (510,'grey hoodie size M with a small coffee stain','Describe the colour, size and any marks.'),
 (511,'toyota fob with a blue house tag',            'What car brand and what is attached?'),
 (513,'card number ending 7730',                     'What are the last four digits of the card?'),
 (515,'black round frame, left arm slightly bent',   'Describe the frame shape and any damage.'),
 (517,'beige tote with a red zip and a library sticker','Describe the colour, zip and any stickers.'),
 (518,'black 10000mah with a cracked corner',        'Describe the colour, capacity and any damage.'),
 (520,'navy cap with yellow logo on the back',       'Describe the colour and the logo placement.'),
 (522,'silver bracelet engraved with initials ng',   'What is engraved on it?'),
 (524,'white stylus with a chewed cap',              'Describe the colour and any damage.');

-- Administrator-editable settings. These are DEFAULTS, not facts about the campus: the
-- exact office location, room number and opening hours were not supplied, so nothing of
-- the sort is invented here. An administrator sets the real values in Admin -> Settings.
INSERT INTO settings (Setting_Key, Setting_Val) VALUES
 ('security_office_name', 'MEU Campus Security Office'),
 ('security_office_name_ar', 'مكتب أمن الحرم الجامعي'),
 ('security_office_instructions', 'Please bring your university ID card.'),
 ('security_office_instructions_ar', 'يرجى إحضار بطاقتك الجامعية.');
