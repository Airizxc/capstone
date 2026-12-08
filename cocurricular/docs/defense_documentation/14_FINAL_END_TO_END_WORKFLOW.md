# 14. Canonical End-to-End Workflow Diagram
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Verified 23-Step End-to-End Workflow

The diagram below reflects the complete 23-step integration lifecycle verified in `scratch/test_phase8_e2e.php`:

```
                 OFFICE OF STUDENT AFFAIRS (OSA)
                                |
                   [Create Accredited Club]
                                |
             [Assign Verified Faculty Adviser]
                                |
                                v
                             STUDENT
                                |
             [Submit Membership Application]
                                |
                                v
                         FACULTY ADVISER
                                |
              [Review Application -> Approve]
                                |
                                v
                             STUDENT
                                |
           [Enrolled as Active Member in my-club.php]
                                |
                                v
                         FACULTY ADVISER
                                |
                 [Create Event (Status: Draft)]
                                |
               [Publish Event -> FCM Web Push]
                                |
                                v
                             STUDENT
                                |
            [Register for Event (Express Interest)]
                                |
                                v
                         FACULTY ADVISER
                                |
               [Review Participant -> Approve]
                                |
           [Launch Attendance Session (attendance-tracker.php)]
                                |
          [Open Session -> Display QR & 6-Digit Code]
                                |
                                v
                             STUDENT
                                |
         [Scan QR / Enter 6-Digit Code (student-attendance.php)]
                                |
             [Atomically Marked Present in Live Roster]
                                |
                                v
                         FACULTY ADVISER
                                |
                   [Close Attendance Session]
                                |
         [Finalize Attendance -> Auto-Absent Processing]
                                |
                     [Session Permanently Locked]
                                |
                                v
                             STUDENT
                                |
          [Review Attendance History & Verified Records]
```

---

## 2. Key Lifecycle Milestones

1. **Governance & Establishment:** OSA creates the student organization and assigns an eligible faculty member as its official adviser.
2. **Membership Onboarding:** Students browse accredited organizations, submit applications, and gain private workspace access upon adviser approval.
3. **Event Execution:** Advisers schedule events and publish them, sending real-time notifications to enrolled members.
4. **Participant Screening:** Interested members register for the event; advisers screen and approve attendees before the session.
5. **Touchless Attendance Check-In:** Attendees verify presence using QR scanning or 6-digit code entry during the active check-in window.
6. **Session Finalization & Audit Immutability:** Finalizing the session converts unrecorded attendees to Absent and locks the session, preserving historical integrity for accreditation audits.
