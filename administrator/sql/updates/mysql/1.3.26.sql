-- 1.3.26: the portal keeps which request each Request Leave attachment belongs to.
CREATE TABLE IF NOT EXISTS `#__biotime_leave_attachments` (
  `request_id` BIGINT NOT NULL,
  `file` VARCHAR(100) NOT NULL,
  `employee_id` BIGINT NOT NULL DEFAULT 0,
  `created` DATETIME NOT NULL,
  PRIMARY KEY (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
