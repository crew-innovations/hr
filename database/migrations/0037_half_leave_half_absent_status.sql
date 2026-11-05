-- Migration 0037 - new attendance status: half the day is leave (from balance) and the other half
-- is absent (deducted). Added to the attendance_records status ENUM.
ALTER TABLE attendance_records
    MODIFY COLUMN status ENUM('present','absent','leave','unpaid_leave','half_day_absent','half_day_leave','half_leave_half_absent','holiday','weekly_off') NOT NULL;
