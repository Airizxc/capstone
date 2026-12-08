# 09. Database Architecture & Data Dictionary
**Co-Curricular Management System | Bestlink College of the Philippines (SMS2)**

---

## 1. Relational Schema Architecture (`cocurricular_db`)

The Co-Curricular subsystem is maintained in `cocurricular_db` and links to `sms2_db.users` through indexed integer user IDs.

```mermaid
erDiagram
    clubs ||--o{ club_officers : "has"
    clubs ||--o{ club_membership_applications : "enrolls"
    clubs ||--o{ club_events : "organizes"
    clubs ||--o{ club_announcements : "publishes"
    
    club_events ||--o{ club_event_participants : "registers"
    club_events ||--o{ club_event_attendance : "schedules"
    
    club_event_attendance ||--o{ club_event_attendance_records : "tracks"
    club_event_participants ||--o{ club_event_attendance_records : "links_to"
    
    users ||--o{ club_membership_applications : "submits"
    users ||--o{ club_event_participants : "joins"
    users ||--o{ cocurricular_notifications : "receives"
    users ||--o{ cocurricular_fcm_tokens : "registers_device"
```

---

## 2. Table Specifications & Column Definitions

1. **`clubs` (11 columns):**
   - `id` (PK, Int), `club_name` (Varchar), `category` (Varchar), `description` (Text), `adviser_id` (FK to `sms2_db.users`), `adviser` (Varchar), `adviser_email` (Varchar), `contact_phone` (Varchar), `status` (Enum: `Active`, `Pending`, `Inactive`), `created_at`, `updated_at`.
2. **`club_membership_applications` (20 columns):**
   - `id` (PK, Int), `club_id` (FK, Int), `user_id` (FK to `users`), `student_id` (Varchar), `reason_for_joining` (Text), `areas_of_interest` (Text), `preferred_participation` (Varchar), `agreement` (Tinyint), `status` (Enum: `Pending`, `Approved`, `Rejected`, `Resigned`, `Removed`), `active_membership_token` (Varchar, Virtual Unique Token), `submitted_at`, `reviewed_at`, `reviewed_by`, `rejection_reason`, `resigned_at`, `removed_by`, `removed_at`, `removal_reason`, `created_at`, `updated_at`.
3. **`club_officers` (5 columns):**
   - `id` (PK, Int), `club_id` (FK, Int), `officer_name` (Varchar), `position` (Varchar), `created_at`.
4. **`club_events` (15 columns):**
   - `id` (PK, Int), `club_id` (FK, Int), `title` (Varchar), `description` (Text), `event_type` (Varchar), `event_date` (Date), `start_time` (Time), `end_time` (Time), `venue` (Varchar), `image_path` (Varchar), `is_pinned` (Tinyint), `status` (Enum: `Draft`, `Published`, `Completed`, `Cancelled`), `created_by` (Int), `created_at`, `updated_at`.
5. **`club_event_participants` (9 columns):**
   - `id` (PK, Int), `event_id` (FK, Int), `club_id` (FK, Int), `user_id` (FK to `users`), `status` (Enum: `Pending`, `Approved`, `Rejected`), `registered_at`, `reviewed_at`, `reviewed_by`, `rejection_note`.
6. **`club_event_attendance` (18 columns):**
   - `id` (PK, Int), `event_id` (FK, Int), `opened_at` (Datetime), `closed_at` (Datetime), `status` (Enum: `Not Started`, `Open`, `Closed`), `created_by` (Int), `created_at`, `updated_at`, `location` (Varchar), `session_date` (Date), `session_start_time` (Time), `session_end_time` (Time), `attendance_open_at` (Datetime), `attendance_deadline` (Datetime), `attendance_method` (Varchar), `access_token` (Varchar 64), `attendance_code` (Varchar 6), `finalized_at` (Datetime).
7. **`club_event_attendance_records` (11 columns):**
   - `id` (PK, Int), `attendance_id` (FK, Int), `event_id` (FK, Int), `participant_id` (FK, Int), `user_id` (FK to `users`), `attendance_status` (Enum: `Not Marked`, `Present`, `Absent`), `marked_at` (Datetime), `marked_by` (Int), `remarks` (Varchar), `created_at`, `updated_at`.
8. **`club_announcements` (12 columns):**
   - `id` (PK, Int), `club_id` (FK, Int), `title` (Varchar), `content` (Text), `posted_at` (Datetime), `is_pinned` (Tinyint), `attachment_path` (Varchar), `is_ai_generated` (Tinyint), `ai_model` (Varchar), `ai_generated_at` (Datetime), `created_at`, `updated_at`.
9. **`cocurricular_notifications` (12 columns):**
   - `id` (PK, Int), `user_id` (FK to `users`), `title` (Varchar), `message` (Text), `type` (Varchar), `related_id` (Int), `related_module` (Varchar), `destination_url` (Varchar), `is_read` (Tinyint), `read_at` (Datetime), `created_at`, `updated_at`.
10. **`cocurricular_fcm_tokens` (9 columns):**
    - `id` (PK, Int), `user_id` (FK to `users`), `fcm_token` (Text), `device_type` (Varchar), `user_agent` (Varchar), `is_active` (Tinyint), `last_used_at` (Datetime), `created_at`, `updated_at`.

---

## 3. Historical Attendance Fixtures
To support institutional accreditation and compliance audits, historical records are preserved:
- **Historical Session ID 21:** Event ID 1 (`status: 'Closed'`, date: `2026-08-27`, location: `"dito sa MV"`, `finalized_at: NULL`).
- **Historical Record ID 20:** Attendance ID 21, User ID 9 (`status: 'Present'`, marked: `2026-08-27 19:53:55`).
Both records were verified as **100% intact and unchanged** after all automated test runs.
