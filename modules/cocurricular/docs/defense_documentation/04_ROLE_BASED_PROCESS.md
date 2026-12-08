# 04. Role-Based Process Workflows
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Student Operational Workflow

```
[Login to SMS2]
       |
[Browse Clubs (club-directory.php)]
       |
[Submit Application (club-registration-portal.php)]
       |
[Wait for Adviser Review (Pending Status)]
       |
[Membership Approved -> Access my-club.php]
       |
[View Published Club Events]
       |
[Express Interest / Register for Event]
       |
[Wait for Participant Approval]
       |
[Receive "Attendance Open" Push Alert]
       |
[Scan QR Code or Input 6-Digit Code (student-attendance.php)]
       |
[Check-In Confirmed -> Marked Present]
       |
[View Finalized Record & Personal Rate in Attendance History]
```

### Detailed Role Functions:
- **Club Discovery:** Browses all active student organizations with filtering and search.
- **Membership Application:** Submits a structured application. Restricted to one active membership/pending application per club.
- **Private Hub Access (`my-club.php`):** Accessible only upon receiving `status = 'Approved'`. Features the pinned hero carousel, announcements feed, interactive calendar, and personal attendance statistics.
- **Event Participation:** Registers for published events via the "Express Interest" button.
- **Touchless Check-In:** Verifies presence using device camera (QR code) or 6-digit code.
- **Security Boundaries:** Students cannot access administrative directories, cannot approve memberships, cannot create events, cannot access `attendance-tracker.php`, and cannot record attendance for other students.

---

## 2. Faculty Adviser Operational Workflow

```
[Login to SMS2 (role: adviser / verified faculty)]
       |
[Access Faculty Workspace (faculty-adviser.php)]
       |
[System Enforces Club Scoping (Assigned Clubs Only)]
       |
[Review Club Membership Applications -> Approve / Reject]
       |
[Create Club Event (Status: Draft) -> Publish Event]
       |
[Review Registered Event Participants -> Approve / Reject]
       |
[Launch Attendance Session (attendance-tracker.php)]
       |
[Display Live QR Code & 6-Digit Code]
       |
[Monitor Real-Time Check-In Roster]
       |
[Close Attendance Session]
       |
[Finalize Attendance -> Auto-Absent Processing -> Session Locked]
```

### Detailed Role Functions:
- **Club-Scoped Workspace:** Accesses `faculty-adviser.php`, which isolates data strictly to clubs where `clubs.adviser_id == currentUserId`.
- **Application Review:** Approves or rejects pending applications, with optional rejection notes.
- **Event Management:** Drafts, edits, publishes, and cancels events for the assigned club.
- **Participant Screening:** Approves registered members before attendance sessions begin.
- **Attendance Operations:** Launches attendance sessions, monitors real-time rosters, closes sessions, and finalizes records (triggering automated Absent marking).
- **Security Boundaries:** An adviser assigned to Club A has **zero visibility and zero mutation rights** over Club B (`HTTP 403 Forbidden`). Advisers cannot create clubs or reassign advisers.

---

## 3. Office of Student Affairs (OSA) Workflow

```
[Login to SMS2 (role: osa / sms_admin)]
       |
[Access Co-Curricular Management (club-directory.php)]
       |
[Create New Club / Toggle Active-Inactive Status]
       |
[Query Verified Faculty -> Assign Club Faculty Adviser]
       |
[Institution-Wide Event Oversight (student-affairs-events.php)]
       |
[Publish Campus Announcements (Manual or AI-Assisted)]
       |
[Institution-Wide Attendance Oversight (attendance-tracker.php)]
       |
[Accreditation & Co-Curricular Activity Auditing]
```

### Detailed Role Functions:
- **Organization Governance:** Creates, updates, activates, and deactivates student organizations.
- **Adviser Assignment:** Appoints verified faculty members from `sms2_db.users` to student organizations.
- **Campus-Wide Oversight:** Monitors events, announcements, and attendance across all campus clubs.
- **Administrative Interventions:** Retains oversight rights to review memberships or manage attendance if an adviser is unavailable.

---

## 4. Superadmin Workflow

```
[Login to SMS2 (role: superadmin)]
       |
[Global System Security & Module Permissions]
       |
[System Maintenance Mode Toggle (module-controls.php)]
       |
[Institutional Oversight & Emergency Audit Logging]
```

### Detailed Role Functions:
- **System Administration:** Global access control, managing database configurations, and setting role permission matrices.
- **Maintenance Controls:** Enforces module maintenance or system maintenance via `module-controls.php`.
- **Audit Compliance:** Reviews system audit logs for administrative operations.
