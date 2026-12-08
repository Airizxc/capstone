# 06. Attendance System Architecture & Security Chain
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Attendance Session State Machine

```
+-----------------------------------------------------------------------------------+
|                                  NOT STARTED                                      |
|  - Session created by Adviser; linked to Published Event with Approved Attendees  |
|  - Generates 64-char QR access_token and unique 6-digit attendance_code           |
|  - Check-in attempts rejected (status: not_open)                                  |
+-----------------------------------------------------------------------------------+
                                         |
                                         | Adviser clicks "Open Attendance"
                                         v
+-----------------------------------------------------------------------------------+
|                                      OPEN                                         |
|  - Check-in active: NOW() >= open_at AND NOW() <= deadline                        |
|  - Approved participants snapshotted to roster as "Not Marked"                    |
|  - Live QR code and 6-digit code projected / displayed                            |
|  - Web Push alert dispatched to all approved participants                         |
+-----------------------------------------------------------------------------------+
                                         |
                                         | Adviser clicks "Close" or Deadline reached
                                         v
+-----------------------------------------------------------------------------------+
|                                     CLOSED                                        |
|  - Check-in disabled; code submissions rejected (status: closed)                  |
|  - Adviser reviews attendance roster and can perform manual adjustments           |
|  - Can be reopened if prior to scheduled deadline                                |
+-----------------------------------------------------------------------------------+
                                         |
                                         | Adviser clicks "Finalize Attendance"
                                         v
+-----------------------------------------------------------------------------------+
|                                   FINALIZED                                       |
|  - Remaining "Not Marked" records atomically updated to "Absent"                  |
|  - finalized_at timestamp permanently recorded                                    |
|  - Session permanently locked against reopening, edits, or overrides              |
+-----------------------------------------------------------------------------------+
```

---

## 2. Check-In & Duplicate Prevention Logic

```
Student Submits QR Token / 6-Digit Code
               |
      [User Authenticated?] -- No --> [HTTP 401 / Login Redirect]
               | Yes
    [Valid CSRF Token?] -- No --> [HTTP 403 Forbidden]
               | Yes
  [Rate Limit Exceeded (>10 fails)?] -- Yes --> [HTTP 429 Lockout]
               | No
     [Session State == 'Open'?] -- No --> [Reject: Session Closed / Not Started]
               | Yes
 [Within Time Window (open <= NOW <= deadline)?] -- No --> [Reject: Deadline Expired]
               | Yes
 [User is Approved Participant in Event?] -- No --> [Reject: Not an Approved Participant]
               | Yes
 [Acquire Row Lock (SELECT ... FOR UPDATE)]
               |
 [Record Already 'Present'?] -- Yes --> [Notice: Already Recorded (Idempotent)]
               | No
 [UPDATE: status='Present', marked_at=NOW(), marked_by=SessionUser]
               |
 [Commit Transaction & Return Success JSON (HTTP 200)]
```

---

## 3. Cryptographic Verification & Verification Chain

To guarantee that an attendance request cannot be spoofed, tampered with, or escalated, every request passes through a 5-tier verification chain:

```
Authenticated User (Session)
            |
    Attendance ID (Valid Session in cocurricular_db)
            |
       Event ID (Matches attendance_session.event_id)
            |
        Club ID (Matches club_events.club_id)
            |
Assigned Faculty Adviser (cocurricularIsFacultyAdviserOfClub() or OSA)
            |
    Authorized Action Executed
```

If an adversary alters `attendance_id`, `event_id`, or `club_id` in the request payload, the chain breaks at step 4 or 5 and execution immediately terminates with `HTTP 400 Bad Request` or `HTTP 403 Forbidden`.

---

## 4. Key Attendance Sub-Processes

### Attendance Creation
- Adviser creates a session for a Published event having approved attendees.
- Generates a unique 64-character alphanumeric `access_token` and a 6-digit numeric `attendance_code`.
- Stores event location, start/end times, and check-in deadline. Initial status is `Not Started`.

### Attendance Opening
- Status updates to `Open`.
- Approved event participants are automatically snapshotted into `club_event_attendance_records` as `Not Marked`.
- Displays the dynamic QR code canvas and 6-digit numeric code on screen.
- Sends an `attendance_open` FCM push alert to all approved participants.

### Dual Check-In Modes
- **Mode A (QR Code Scan):** Encodes the URL containing the 64-character token (`/pages/student-attendance.php?session={token}`). The student scans the code, and their device automatically validates and confirms attendance.
- **Mode B (6-Digit Numeric Code):** The student manually enters the 6-digit code on the check-in screen. Useful when camera permissions are blocked or device hardware is limited.

### Live Monitoring & Roster Oversight
- Real-time roster displays counts for Present, Absent, and Not Marked.
- Faculty advisers can manually adjust statuses for walk-in attendees or extenuating circumstances before finalization.

### Session Finalization & Auto-Absent Engine
- Finalizing the session automatically updates all remaining `Not Marked` entries to `Absent`.
- Sets `finalized_at = NOW()`, permanently locking the session against reopening, manual edits, or further check-ins.
