# 02. System Overview & Architecture
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Executive Definition
The **Co-Curricular Management System** is a dedicated enterprise module integrated into **Bestlink College of the Philippines’ Student Management System 2 (SMS2)**. It modernizes, centralizes, and automates student organizations, club memberships, campus events, participant approval pipelines, real-time attendance verification, official announcements, and push notifications.

---

## 2. Purpose & Problem Solved
Prior to this system, co-curricular operations relied on manual paper registration forms, unverified physical attendance logbooks, disorganized social media announcements, and delayed adviser approvals. This system solves:
- **Proxy attendance / fraudulent sign-ins:** Eliminated via time-windowed QR codes and dynamic 6-digit session codes bound to approved participants.
- **Unauthorized organization access:** Enforces strict role-based and club-isolated permissions.
- **Information latency:** Provides real-time notifications via in-app feeds and Firebase Cloud Messaging (FCM HTTP v1) Web Push.
- **Administrative overhead:** Automates attendance finalization with auto-Absent conversion and AI-assisted announcement drafting.

---

## 3. User Personas
- **Students (`role: student`):** Browse active clubs, submit membership applications, access the private club workspace (`my-club.php`), express interest in events, check in to attendance sessions via QR or 6-digit code, and review attendance history.
- **Faculty Advisers (`role: adviser` / verified faculty):** Access their assigned club workspace (`faculty-adviser.php`), review student membership applications, create/publish club events, approve participant registrations, launch/monitor attendance sessions, and finalize rosters.
- **Office of Student Affairs (`role: osa` / `sms_admin`):** Institutional oversight across all clubs, club creation and status toggling, assigning verified faculty advisers to clubs, cross-organization event oversight, announcement publishing, and attendance auditing.
- **Superadmin (`role: superadmin`):** System-wide administration, core role/permission matrix management, maintenance control toggling, and global audit logging.

---

## 4. Integration with SMS2
- **Unified Authentication:** Utilizes SMS2 session management (`includes/authentication.php`), validating session tokens, active status, and maintenance mode.
- **Shared User Repository:** Reads user accounts, names, emails, and canonical roles directly from `sms2_db.users`.
- **Database Separation:** All co-curricular operational data (clubs, memberships, events, attendance, notifications, FCM tokens) resides in the isolated `cocurricular_db` database, linked by indexed user IDs without altering core SMS2 tables.
- **Design System Conformance:** Utilizes the SMS2 layout engine (`includes/layout-start.php`, `navbar.php`, `sidebar.php`, `breadcrumbs.php`), adhering strictly to institutional styling tokens and dark/light mode standards.

---

## 5. Architectural Overview

```
+---------------------------------------------------------------------------------------------------+
|                                      CLIENT BROWSER LAYER                                         |
|  - Student Club Directory & Workspace (club-directory.php, my-club.php)                           |
|  - Faculty Adviser Workspace (faculty-adviser.php)                                                |
|  - Attendance Live Tracker & Check-In (attendance-tracker.php, student-attendance.php)            |
|  - Service Worker Web Push Receiver (firebase-messaging-sw.js, cocurricular-fcm.js)               |
+---------------------------------------------------------------------------------------------------+
                                                  | HTTPS / Session Cookies / CSRF Tokens
+---------------------------------------------------------------------------------------------------+
|                                     APPLICATION / ROUTING LAYER                                   |
|  - Session & RBAC Enforcement: requireAuth(), smsRoleAllowedForModule(), requireCsrf()            |
|  - API Endpoints: attendance-process.php, notifications.php, fcm-token.php, assign-adviser.php    |
|  - Background Services: process-attendance-notifications.php (CLI / Cron)                         |
+---------------------------------------------------------------------------------------------------+
                         |                                               |
+---------------------------------------------------+   +-------------------------------------------+
|            EXTERNAL SERVICE INTEGRATIONS          |   |            DATA ACCESS LAYER              |
|  - Google FCM HTTP v1 API (OAuth 2.0 JWT Dispatch)|   |  - getDatabaseConnection() -> sms2_db     |
|  - OpenAI GPT-4.1 API (Announcement Draft Engine) |   |  - getCocurricularConnection()            |
+---------------------------------------------------+   |       -> cocurricular_db (10 Tables)     |
                                                        +-------------------------------------------+
```
