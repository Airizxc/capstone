# 13. Scope Traceability: Original Scope vs. Enhancements
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Architectural Scope Evolution

```
+---------------------------------------------------------------------------------------------------+
| ORIGINAL MANUSCRIPT BASELINE                                                                      |
|  - Student Club Directory & Profiles                                                              |
|  - Online Student Membership Application Form                                                     |
|  - Club Events Publishing Calendar                                                                |
|  - QR Code Attendance Scanning                                                                    |
|  - Official Announcements Board                                                                   |
|  - Student Attendance History & Profile Log                                                      |
+---------------------------------------------------------------------------------------------------+
                                                  |
                                                  v  Implemented with Architectural Enhancements
+---------------------------------------------------------------------------------------------------+
| IMPLEMENTATION & TECHNICAL ENHANCEMENTS                                                           |
|  - Faculty Adviser Club Scoping (Advisers isolated strictly to their assigned clubs)              |
|  - 6-Digit Fallback Numeric Code (Ensures check-in accessibility on all mobile browsers)          |
|  - 4-State Attendance Session Lifecycle (Not Started -> Open -> Closed -> Finalized)              |
|  - Auto-Absent Marking & Permanent Finalization Lock (Ensures audit data integrity)               |
|  - Dual Participant Review Pipeline (Student registration -> Adviser approval -> Attendance)      |
|  - Firebase Cloud Messaging HTTP v1 Web Push Engine (Background alerts to student devices)       |
|  - OpenAI GPT-4.1 Announcement Drafting Assistant (Assisted drafting with human editorial approval)|
|  - Brute-Force Rate Limiting (10-attempt lockout on attendance endpoints)                        |
|  - Session Identity Binding (Client-submitted user IDs ignored to prevent impersonation)         |
+---------------------------------------------------------------------------------------------------+
```

---

## 2. Detailed Classification & Purpose Table

| Feature / Process | Scope Origin | Classification | Reason / Architectural Purpose |
| :--- | :--- | :--- | :--- |
| **Club Directory & Cards** | Manuscript | Original Requirement | Allows students to discover campus organizations. |
| **Membership Application Form** | Manuscript | Original Requirement | Replaces paper membership application forms. |
| **Faculty Club Assignment** | Architecture | Added Functional Process | Enables OSA to formally assign faculty members to specific clubs. |
| **Faculty Adviser Club Scoping** | Architecture | Security Improvement | Prevents cross-club data manipulation between faculty advisers. |
| **Draft / Published Event States** | Implementation | Implementation Detail | Allows advisers to draft events before public release. |
| **Two-Step Participant Approval** | Implementation | Implementation Detail | Ensures event capacity and participant eligibility before attendance. |
| **QR Code Attendance** | Manuscript | Original Requirement | Enables fast, touchless attendance check-in. |
| **6-Digit Attendance Code** | Implementation | Added Functional Process | Fallback mechanism for camera or browser permission issues. |
| **Auto-Absent Finalization** | Quality Assurance | Security / QA Improvement | Eliminates manual absence marking and prevents post-event tampering. |
| **Rate-Limiting Lockout** | Security Audit | Security Improvement | Defends against automated brute-force guessing of attendance codes. |
| **Session-Bound Identity** | Security Audit | Security Improvement | Binds all operations to authenticated session state, preventing impersonation. |
| **OpenAI GPT-4.1 Drafting** | Implementation | Implementation Detail | Assists club leaders in drafting clear announcements; requires human approval. |
| **FCM Web Push Dispatcher** | Architecture | Added Functional Process | Delivers real-time alerts even when the browser tab is inactive. |
| **Environment Variable Fix** | Pre-Phase 8 QA | Bug Fix / QA Improvement | Resolves environmental variable collusion between `cocurricular_db` and `sms2_db`. |
