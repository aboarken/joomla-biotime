-- 1.3.26: the portal keeps which request each Request Leave attachment belongs to.
CREATE TABLE IF NOT EXISTS "#__biotime_leave_attachments" (
  "request_id" bigint NOT NULL,
  "file" varchar(100) NOT NULL,
  "employee_id" bigint DEFAULT 0 NOT NULL,
  "created" timestamp without time zone NOT NULL,
  PRIMARY KEY ("request_id")
);
