# 11. Capstone Defense Q&A Preparation
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. General System Questions

### Q1: What is the Co-Curricular Management System?
- **Short Answer:** It is an enterprise module within SMS2 that digitizes student clubs, membership applications, event management, real-time QR/code attendance tracking, and push notifications for Bestlink College of the Philippines.
- **Technical Answer:** The system is a modular subsystem in `modules/cocurricular` operating on an isolated database (`cocurricular_db`) while sharing authentication, audit logging, and user accounts with the central `sms2_db`. It provides role-scoped portals for Students, Faculty Advisers, and OSA Administrators.

### Q2: What specific problem does the system solve?
- **Short Answer:** It eliminates manual paper sign-up sheets, unverified attendance rosters, slow paper-based club applications, and uncoordinated campus announcements.
- **Technical Answer:** It automates co-curricular operations through database-enforced membership states, cryptographically generated QR/numeric attendance codes with anti-tamper locking, real-time FCM HTTP v1 push notifications, and OpenAI GPT-4.1 assisted announcement drafting.

### Q3: Who are the users of the system?
- **Short Answer:** Students, Faculty Advisers, the Office of Student Affairs (OSA), and Superadmins.
- **Technical Answer:** User identities are resolved from `sms2_db.users`. Students (`role: student`) manage club participation; Faculty Advisers (`role: adviser` / verified faculty) manage their assigned organizations; OSA Administrators (`role: osa`, `sms_admin`) exercise institutional oversight; and Superadmins (`role: superadmin`) maintain core system settings.

---

## 2. Technical & Architectural Questions

### Q4: Why use native PHP and MariaDB instead of a JavaScript framework or NoSQL?
- **Short Answer:** Native PHP and MariaDB provide seamless integration with the host SMS2 enterprise codebase without introducing unnecessary runtime overhead or conflicting dependencies.
- **Technical Answer:** Native PHP 8.x ensures full compatibility with the existing SMS2 layout engine, session architecture, and database abstractions. MariaDB provides ACID transactions with row-level locking (`SELECT ... FOR UPDATE`), which is critical for preventing duplicate attendance check-ins during high-concurrency event check-in windows.

### Q5: How is data separated between SMS2 and the Co-Curricular module?
- **Short Answer:** The core system uses `sms2_db`, while co-curricular activities use `cocurricular_db`. They communicate safely using user IDs.
- **Technical Answer:** The Co-Curricular module uses a dedicated connection function (`getCocurricularConnection()`) configured for `cocurricular_db`. User information is read from `sms2_db.users` via cross-database queries or standard PDO calls, maintaining referential integrity without modifying the core SMS2 schema.

---

## 3. Security & Access Control Questions

### Q6: How do you prevent Faculty Adviser A from viewing or modifying Club B’s records?
- **Short Answer:** The system verifies the adviser's assigned club ID on every request before granting access.
- **Technical Answer:** Every faculty endpoint checks `cocurricularIsFacultyAdviserOfClub($currentUserId, $clubId)`. If the adviser's user ID is not associated with that club in `cocurricular_db.clubs`, the server aborts with `HTTP 403 Forbidden`. The club selection dropdown in the UI also filters out unassigned clubs.

### Q7: How do you prevent students from spoofing attendance using someone else’s Student ID?
- **Short Answer:** Check-in relies on the authenticated session user, not form input.
- **Technical Answer:** The attendance processing endpoint (`student-attendance-process.php`) ignores any client-supplied `user_id` in `$_POST`. The recording transaction explicitly uses `(int) $_SESSION['user_id']`, ensuring that attendance is credited only to the currently logged-in user.

### Q8: How does the system prevent brute-force attacks on the 6-digit attendance code?
- **Short Answer:** Failed attempts are rate-limited, locking the user out after 10 bad guesses.
- **Technical Answer:** Each failed code validation increments an attempt counter bound to the user's session. Upon reaching 10 consecutive failed attempts, the endpoint returns `HTTP 429 Too Many Requests` and blocks further submissions for that session window.

---

## 4. Attendance System Questions

### Q9: Why provide both a QR Code and a 6-digit code for attendance?
- **Short Answer:** The QR code offers fast scanning, while the 6-digit code serves as a reliable fallback for devices with camera or browser issues.
- **Technical Answer:** The QR code encodes a full URL containing a 64-character token (`access_token`), allowing immediate check-in on modern smartphones. The 6-digit numerical code (`attendance_code`) allows manual entry on mobile or desktop browsers when camera permissions are restricted. Both validate against the same session rules.

### Q10: What occurs when attendance is finalized, and can it be reopened?
- **Short Answer:** Unrecorded participants are marked Absent, and the session is permanently locked.
- **Technical Answer:** An atomic transaction updates all remaining `Not Marked` records in `club_event_attendance_records` to `Absent`, updates the session status to `Closed`, and sets `finalized_at = NOW()`. Once `finalized_at` is set, all reopening, check-in, or editing operations are rejected by server-side business rules.

---

## 5. Notification & AI Questions

### Q11: How does Firebase Cloud Messaging (FCM) work in the system?
- **Short Answer:** The backend sends web push notifications directly to students' browsers using Google's FCM HTTP v1 API.
- **Technical Answer:** Client browsers register a Service Worker (`firebase-messaging-sw.js`) and send device tokens to `endpoints/fcm-token.php`. When a notification event occurs, the server generates a Google OAuth 2.0 JWT using a service account private key, obtains a bearer token, and dispatches an HTTP v1 payload to FCM. The Service Worker displays the notification even if the tab is inactive.

### Q12: Does OpenAI GPT-4.1 automatically publish club announcements?
- **Short Answer:** No. The AI drafts the content, but an authorized human must review, edit, and publish it.
- **Technical Answer:** The AI integration (`cocurricular-ai.php`) operates as an assistive drafting tool. It takes prompt parameters and returns structured title/content suggestions. These suggestions populate form fields in the admin interface, requiring explicit human review and authorization before saving to `club_announcements`. Audit columns record that the draft was AI-assisted.

---

## 6. QA & Completion Questions

### Q13: Were any bugs discovered during Phase 8, and how were they fixed?
- **Short Answer:** Yes, two defects were identified and resolved without modifying database structures.
- **Technical Answer:** 
  1. An environment variable key in `.env` (`DB_NAME=cocurricular_db`) inadvertently overrode SMS2's core database connection name. Renaming it to `COCURRICULAR_DB_NAME` resolved the issue.
  2. An array key access in `attendance-tracker.php:71` triggered a PHP notice when no session was active. Replacing `$sessionData['access_token']` with `!empty($sessionData['access_token'])` resolved the notice.
  Both fixes were verified with full regression test passes.

### Q14: What is the final completion percentage of the project?
- **Short Answer:** The software implementation is 100% complete; overall capstone package completion is 98%.
- **Technical Answer:** The software is 100% complete and fully verified across all 8 phases (363/363 automated test assertions passed). The overall capstone project is at 98%, with only physical manuscript binding and final oral presentation delivery remaining.
