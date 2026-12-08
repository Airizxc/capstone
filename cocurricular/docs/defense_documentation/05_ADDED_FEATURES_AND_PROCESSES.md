# 05. Traceability Matrix: Original vs. Added Features
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Traceability & Classification Matrix

| Feature / Process | In Manuscript? | In Implementation? | Classification | Technical & Architectural Explanation |
| :--- | :---: | :---: | :---: | :--- |
| **Club Directory & Profiles** | YES | YES | **Original Requirement** | Central listing of accredited student organizations with descriptions, categories, and contact info. |
| **Student Membership Application** | YES | YES | **Original Requirement** | Online form capturing reasons for joining, interests, and student agreements. |
| **Faculty Adviser Club Scoping** | NO | YES | **Added Functional Process** | Limits Faculty Advisers strictly to their assigned organization(s), preventing cross-club tampering. |
| **Faculty Adviser Assignment UI** | NO | YES | **Added Functional Process** | Dedicated modal and endpoint (`endpoints/assign-adviser.php`) enabling OSA to assign verified faculty. |
| **My Club Private Workspace** | YES | YES | **Original Requirement** | Dedicated student hub (`my-club.php`) accessible only to approved club members. |
| **Event Scheduling & Publication** | YES | YES | **Original Requirement** | Lifecycle states: `Draft`, `Published`, `Completed`, `Cancelled`. |
| **Participant Registration Approval** | NO | YES | **Implementation Detail** | Two-step participant review: student registers (`Pending`), adviser approves (`Approved`) before attendance. |
| **QR Code Attendance Tracking** | YES | YES | **Original Requirement** | Generates dynamic QR codes linked to secure session access tokens for quick check-in. |
| **6-Digit Attendance Numeric Code** | NO | YES | **Added Functional Process** | Fallback numerical code for students with camera issues or mobile browser constraints. |
| **Attendance 4-State Lifecycle** | NO | YES | **Implementation Detail** | Formalized session lifecycle: `Not Started` &rarr; `Open` &rarr; `Closed` &rarr; `Finalized`. |
| **Auto-Absent Finalization Engine** | NO | YES | **Security / QA Improvement** | Atomic conversion of unrecorded attendees to `Absent` upon finalization with permanent session locking. |
| **Rate-Limiting (Brute-Force Lockout)** | NO | YES | **Security / QA Improvement** | Blocks attendance check-in after 10 failed 6-digit code attempts (`HTTP 429 Too Many Requests`). |
| **Session-Bound Identity Enforcement** | NO | YES | **Security / QA Improvement** | Ignores client-supplied `user_id` parameters in check-in requests; binds identity strictly to `$_SESSION['user_id']`. |
| **Event-to-Club Mismatch Protection** | NO | YES | **Security / QA Improvement** | Prevents parameter tampering by verifying that `event_id` belongs to the adviser's assigned `club_id`. |
| **OpenAI GPT-4.1 Announcement Assistant** | NO | YES | **Implementation Detail** | Assisted drafting tool using structured prompts and anti-hallucination guardrails; requires human review. |
| **FCM HTTP v1 Web Push Notifications** | NO | YES | **Added Functional Process** | Browser push notifications via Google Service Account OAuth 2.0 and Service Worker (`firebase-messaging-sw.js`). |
| **Automated Deadline Reminder Job** | NO | YES | **Implementation Detail** | Background CLI script (`process-attendance-notifications.php`) notifying unrecorded attendees 30 min before cut-off. |
| **Database Environment Isolation** | NO | YES | **Bug Fix / QA Improvement** | Renamed `.env` database key to `COCURRICULAR_DB_NAME` to prevent clobbering main `sms2_db` connection. |

---

## 2. Categorization Summary

- **Original Requirements (Manuscript Baseline):** Core functional goals explicitly envisioned during project proposal (Club discovery, membership applications, private club hub, event calendar, QR attendance, and profile history).
- **Added Functional Processes (Operational Enablers):** Practical workflows required to make the system operational in a real school environment (Faculty adviser assignment, 6-digit backup code, Web Push notifications, adviser club scoping).
- **Implementation Details (Refinements):** Architectural solutions structuring data and user flows (2-step participant registration, 4-state session lifecycle, scheduled reminder cron job, AI drafting assistance).
- **Security & QA Improvements (Integrity Guards):** Defensive controls protecting data from tampering, concurrency bugs, and brute-force attacks (Auto-Absent finalization, rate limiting, session-bound identity, row-level database locking).
