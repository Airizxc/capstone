# 07. Notification System & Real-Time Push Engine
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Dual-Channel Notification Architecture

The Co-Curricular notification subsystem utilizes a dual-channel architecture:
1. **Persistent In-App Notifications:** Database-backed alerts displayed in SMS2 navigation bars, club hubs, and dedicated feeds.
2. **Web Push Notifications (FCM HTTP v1):** Real-time browser push notifications delivered via Firebase Cloud Messaging even when the browser tab is closed.

```
+-----------------------------------------------------------------------------------+
|                             LIFECYCLE TRIGGER EVENT                               |
|   (Membership Decision, Event Published, Attendance Open, Attendance Closed)     |
+-----------------------------------------------------------------------------------+
                                         |
                                         v
+-----------------------------------------------------------------------------------+
|                        RECIPIENT RESOLUTION & ISOLATION                           |
|  - Membership Approval -> Targeted Student User ID                                |
|  - Event Published -> All Approved Members of the Hosting Club                    |
|  - Attendance Open -> Approved Event Participants Only                            |
+-----------------------------------------------------------------------------------+
                                         |
                                         v
+-----------------------------------------------------------------------------------+
|                  1. IN-APP PERSISTENCE (cocurricular_notifications)               |
|  - INSERT: user_id, title, message, type, related_id, destination_url             |
|  - is_read = 0, read_at = NULL, batch_key = cocurricular:{id}                     |
+-----------------------------------------------------------------------------------+
                                         |
                                         v
+-----------------------------------------------------------------------------------+
|                  2. FCM HTTP v1 DISPATCH (cocurricular-fcm-dispatcher.php)        |
|  - Query active device tokens from cocurricular_fcm_tokens                        |
|  - Parse service account JSON: modules/cocurricular/config/firebase-service-acct  |
|  - Mint Google OAuth 2.0 Access Token via RS256 JWT assertion                     |
|  - Dispatch POST to: https://fcm.googleapis.com/v1/projects/{proj}/messages:send  |
+-----------------------------------------------------------------------------------+
                                         |
                                         v
+-----------------------------------------------------------------------------------+
|                  3. CLIENT SERVICE WORKER & PRESENTATION                          |
|  - firebase-messaging-sw.js handles 'push' event in background                    |
|  - self.registration.showNotification(title, { body, icon, data: { url } })      |
|  - Clicking push notification opens SMS2 target page                              |
+-----------------------------------------------------------------------------------+
```

---

## 2. Notification Event Triggers

| Event Trigger | Recipient Group | Notification Type (`type`) | Message Summary |
| :--- | :--- | :--- | :--- |
| **Membership Approved** | Applicant Student | `membership_approved` | Notifies student that their club application has been approved. |
| **Membership Rejected** | Applicant Student | `membership_rejected` | Informs student of rejection, including review notes. |
| **Event Published** | Approved Club Members | `event_new` | Alerts members to a newly scheduled club event. |
| **Participation Approved** | Registered Student | `participation_approved` | Confirms eligibility to attend the event. |
| **Participation Rejected** | Registered Student | `participation_rejected` | Explains why event registration was declined. |
| **Attendance Session Open** | Approved Attendees | `attendance_open` | Prompts students to scan QR or enter code at the venue. |
| **Attendance Session Closed** | Approved Attendees | `attendance_closed` | Notifies attendees that the check-in window has ended. |
| **Deadline Reminder (Cron)** | Unmarked Attendees | `attendance_deadline_reminder`| Warns students 30 minutes before cut-off to prevent unexcused absences. |
| **Official Announcement** | Approved Club Members | `announcement_new` | Broadcasts club updates and news items. |

---

## 3. AI-Assisted Announcements & Human Editorial Authority

- **Model Used:** OpenAI GPT-4.1.
- **Workflow:** When an authorized user requests assistance, the system sends prompt topics to `endpoints/generate-announcement.php`. The model produces title, summary, and announcement text under strict temperature and system constraints forbidding invented dates or fees.
- **Human Review Safeguard:** The AI engine **never** publishes directly. Generated drafts populate form fields for human editing, review, and explicit submission. Every AI-assisted announcement records audit columns (`is_ai_generated = 1`, `ai_model = 'gpt-4.1'`, `ai_generated_at = NOW()`).
