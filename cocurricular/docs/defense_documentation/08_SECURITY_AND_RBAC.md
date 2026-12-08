# 08. Security Architecture, RBAC & Defensive Controls
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Threat Mitigation Matrix

| Security Control | Threat Mitigated | Defensive Validation Implemented | Verified System Behavior |
| :--- | :--- | :--- | :--- |
| **Authentication Enforcement** | Unauthenticated access to private portals or endpoints. | `requireAuth()` invoked on all 24 pages and 5 endpoints. | Unauthenticated requests redirected to login or returned `HTTP 401/403`. |
| **Role-Based Access Control (RBAC)** | Unauthorized roles accessing administrative functions. | `smsRoleAllowedForModule(['osa', 'superadmin'], 'cocurricular')`. | Students and staff (Finance, HR) denied access with `HTTP 403`. |
| **Faculty Club Scoping** | Faculty Adviser A tampering with or viewing Faculty Adviser B’s club data. | `cocurricularIsFacultyAdviserOfClub($userId, $clubId)` strictly validated. | Cross-club requests rejected with `HTTP 403 Forbidden`. |
| **CSRF Token Validation** | Cross-Site Request Forgery via third-party web pages. | `csrfVerify($_POST['csrf_token'])` on all POST operations. | Requests missing or bearing invalid CSRF tokens aborted with `HTTP 403`. |
| **Session Identity Binding** | Impersonation / ID spoofing via manipulated form payloads. | Client-supplied `user_id` fields ignored; queries use `(int) $_SESSION['user_id']`. | Attendance and applications bind strictly to authenticated identity. |
| **Parameter Tampering Prevention** | Forged club/event combinations to bypass scoping. | Server verifies that `event_id` belongs to the claimed `club_id`. | Mismatches abort immediately with `HTTP 400 Bad Request`. |
| **Attendance Rate Limiting** | Brute-force guessing of 6-digit attendance codes. | Sliding-window attempt tracker in session/cache. | 10 incorrect attempts triggers lockout returning `HTTP 429 Too Many Requests`. |
| **Race Condition Mitigation** | Double check-ins via concurrent network requests. | Database row locks (`SELECT ... FOR UPDATE`) in check-in transactions. | Concurrent requests return idempotent `already_recorded` status. |
| **Historical Data Immutability** | Accidental overwriting or deleting of audit fixtures. | Hardcoded test exclusions and read-only status checks on finalized sessions. | Session 21 and Record 20 confirmed 100% untouched across all test suites. |
| **Database Environment Isolation** | Subsystem environment variables polluting SMS2 globals. | Renamed `.env` configuration key to `COCURRICULAR_DB_NAME`. | Main SMS2 connection connects to `sms2_db`; Co-Curricular connects to `cocurricular_db`. |

---

## 2. Security Chain Analysis: Threat & Defense Walkthrough

### Threat 1: Session Impersonation via Form User ID Spoofing
- **Vector:** An attacker intercepts the check-in request and modifies `user_id=12` to `user_id=9` to mark attendance for another student.
- **Defense:** The application discards any `user_id` present in `$_POST`. The database query binds directly to `(int) $_SESSION['user_id']`.
- **Result:** The system records attendance only for the currently authenticated session user.

### Threat 2: Cross-Adviser Club Tampering
- **Vector:** Faculty Adviser A (assigned to Club 1) sends a POST request with `club_id=2` to approve memberships in Club 2.
- **Defense:** `faculty-adviser.php` and `attendance-process.php` execute `cocurricularIsFacultyAdviserOfClub($currentUserId, $targetClubId)`.
- **Result:** The server detects that Adviser A is not assigned to Club 2 and halts execution with `HTTP 403 Unauthorized`.

### Threat 3: Attendance Code Brute-Force Guessing
- **Vector:** An attacker outside the venue uses an automated script to cycle through 6-digit codes (000000–999999).
- **Defense:** The validation endpoint tracks failed submissions per session.
- **Result:** The 10th consecutive failure triggers an automatic lockout returning `HTTP 429 Too Many Requests`, blocking automated attacks.

### Threat 4: Reopening Finalized Sessions
- **Vector:** An attacker attempts to alter a finalized attendance record after an event concludes.
- **Defense:** All attendance update routines check `if (!empty($session['finalized_at']))`.
- **Result:** Finalized sessions are permanently locked against modifications or check-ins.
