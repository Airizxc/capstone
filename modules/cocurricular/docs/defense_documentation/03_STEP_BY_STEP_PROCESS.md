# 03. Step-by-Step System Process Flow
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## Complete 20-Step End-to-End Operational Lifecycle

```
[1. Auth] -> [2. Club Create] -> [3. Adviser Assign] -> [4. Apply] -> [5. Member Approve]
     |
[6. Event Create] -> [7. Publish] -> [8. Announce] -> [9. FCM Push] -> [10. Event Register]
     |
[11. Part. Approve] -> [12. Att. Create] -> [13. Att. Open] -> [14. Check-In] -> [15. Monitor]
     |
[16. Att. Close] -> [17. Finalize] -> [18. Att. History] -> [19. In-App Feed] -> [20. Reporting]
```

---

### Step 1 – Authentication & Persona Resolution
- **Actor:** Any user (Student, Faculty, OSA, Superadmin).
- **Process:** The user accesses SMS2 and submits credentials through `/login/login.php`. SMS2 validates password hashes and populates `$_SESSION['user_id']`, `$_SESSION['user_role_key']`, and session tokens. `requireAuth()` verifies session validity, checks maintenance status, and updates online presence.
- **Classification:** *Explicitly stated in manuscript.*

### Step 2 – Club Creation
- **Actor:** OSA Administrator (`role: osa`, `sms_admin`).
- **Process:** OSA opens `club-directory.php` and initiates club registration. Validates unique club name, category, and description. Inserts record into `cocurricular_db.clubs` with `status = 'Active'`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 3 – Faculty Adviser Assignment
- **Actor:** OSA Administrator.
- **Process:** OSA selects an active club and opens the assignment modal (`endpoints/assign-adviser.php`). The system queries `sms2_db.users` via `cocurricularGetEligibleFacultyUsers()` to list valid faculty accounts. Setting an adviser updates `clubs.adviser_id`, synchronizing `adviser` and `adviser_email`.
- **Classification:** *Added functional process.*

### Step 4 – Membership Application
- **Actor:** Student (`role: student`).
- **Process:** Student browses active clubs in `club-directory.php` and accesses `club-registration-portal.php`. Submits statement of interest, participation preferences, and agreement. The system verifies no existing active membership exists and inserts record into `club_membership_applications` with `status = 'Pending'`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 5 – Membership Approval & Roster Enrollment
- **Actor:** Assigned Faculty Adviser (or OSA oversight).
- **Process:** The adviser navigates to `faculty-adviser.php`. The system verifies the adviser is assigned to the club (`cocurricularIsFacultyAdviserOfClub()`). Adviser reviews pending applicants and clicks Approve. Record transitions to `status = 'Approved'`, setting `active_membership_token = 'ACTIVE'`, `reviewed_by`, and `reviewed_at`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 6 – Event Creation
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser submits event details (title, description, event date, venue, start/end time, banner image) in `faculty-adviser.php`. System validates that end time is after start time and inserts into `club_events` with `status = 'Draft'`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 7 – Event Publication
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser clicks Publish on a Draft event. The system updates `club_events.status = 'Published'`. Event becomes visible to students on the public calendar and in `my-club.php`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 8 – Announcement Publishing & AI Assistance
- **Actor:** Assigned Faculty Adviser or OSA.
- **Process:** Author can compose manually or input prompt bullet points into `endpoints/generate-announcement.php`. The backend invokes OpenAI GPT-4.1 with anti-hallucination guardrails to generate structured JSON drafts. The human author retains full editorial control to review, edit, and publish to `club_announcements`.
- **Classification:** *Implementation detail / enhancement (Human review: Explicit; AI drafting: Enhancement).*

### Step 9 – Real-Time Notification & FCM Dispatch
- **Actor:** Automated System Notification Engine.
- **Process:** Publication triggers `cocurricularNotifyEventPublished()`. The system identifies approved club members, creates persistent records in `cocurricular_notifications`, and invokes `cocurricularDispatchFcmV1()` to push background alerts to registered student devices.
- **Classification:** *Added functional process.*

### Step 10 – Event Participant Registration
- **Actor:** Approved Student Member.
- **Process:** Student views the published event in `my-club.php` and clicks "Express Interest / Register". System confirms active membership and creates a record in `club_event_participants` with `status = 'Pending'`.
- **Classification:** *Explicitly stated in manuscript.*

### Step 11 – Participant Registration Approval
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser reviews registered students for capacity and eligibility. Approving updates participant `status = 'Approved'`, recording `reviewed_by` and `reviewed_at`. System sends an approval notification to the student.
- **Classification:** *Implementation detail / enhancement.*

### Step 12 – Attendance Session Creation
- **Actor:** Assigned Faculty Adviser.
- **Process:** In `attendance-tracker.php`, adviser initiates attendance for an event having approved participants. The system generates a cryptographically secure 64-character `access_token` and a unique 6-digit numeric `attendance_code`, inserting the session into `club_event_attendance` (`status = 'Not Started'`).
- **Classification:** *Added functional process.*

### Step 13 – Attendance Session Opening
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser clicks "Open Attendance". System sets `status = 'Open'`, sets `attendance_open_at = NOW()`, snapshots all approved participants into `club_event_attendance_records` as `Not Marked`, renders the live QR code and 6-digit code on screen, and sends an `attendance_open` alert to approved attendees.
- **Classification:** *Added functional process.*

### Step 14 – Student Check-In
- **Actor:** Registered Student.
- **Process:** Student opens `student-attendance.php`, scans the QR code or enters the 6-digit code. System validates session state (`Open`), participant eligibility (`Approved`), and duplicate status via atomic database row locking (`FOR UPDATE`). Upon validation, updates status to `Present`, recording `marked_at = NOW()` and `marked_by = student_user_id`.
- **Classification:** *Added functional process.*

### Step 15 – Live Attendance Monitoring
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser monitors `attendance-tracker.php`. The interface displays real-time summary counts (Present, Absent, Not Marked) and attendee rosters. Adviser may manually record walk-in overrides if authorized.
- **Classification:** *Added functional process.*

### Step 16 – Attendance Session Closing
- **Actor:** Assigned Faculty Adviser.
- **Process:** When the session concludes or reaches deadline, adviser clicks "Close Session". System updates `status = 'Closed'` and records `closed_at = NOW()`. Check-in endpoints immediately reject subsequent code submissions.
- **Classification:** *Added functional process.*

### Step 17 – Attendance Finalization & Auto-Absent Processing
- **Actor:** Assigned Faculty Adviser.
- **Process:** Adviser clicks "Finalize Attendance". System executes an atomic transaction that converts all remaining `Not Marked` records to `Absent`, updates `status = 'Closed'`, stamps `finalized_at = NOW()`, and permanently locks the session against edits or reopening.
- **Classification:** *Security / QA improvement.*

### Step 18 – Student Attendance History Verification
- **Actor:** Student.
- **Process:** Student navigates to `student-attendance.php` or `my-club.php`. Personal attendance rates are dynamically calculated based on finalized sessions (`Present / Total Sessions`), displaying verified records with timestamps.
- **Classification:** *Explicitly stated in manuscript.*

### Step 19 – Notification Feed & Read State Tracking
- **Actor:** Student / Adviser.
- **Process:** Users view notifications in the floating bell dropdown or dedicated page. Clicking an item marks it read via `endpoints/notifications.php?action=mark_read`, reducing unread badge counts and navigating to the relevant entity.
- **Classification:** *Added functional process.*

### Step 20 – Reporting & Historical Audit Logs
- **Actor:** OSA Administrator / Adviser.
- **Process:** System compiles historical logs across events, rosters, officer elections, and attendance rates. All finalized sessions and historical attendance fixtures (such as historical Session 21 and Record 20) remain immutably preserved for accreditation audits.
- **Classification:** *Explicitly stated in manuscript.*
