-- Wolca school database schema (MariaDB 10.4 / XAMPP)
-- Import: phpMyAdmin > Import, or  mysql -u root < db/schema.sql
-- This file never drops anything. It stops with an error if a table already exists.

CREATE DATABASE IF NOT EXISTS wolca_db
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE wolca_db;

-- ---------------------------------------------------------------------------
-- Users and roles
-- ---------------------------------------------------------------------------

-- Add a row here to create a new administration office (e.g. library, transport).
CREATE TABLE roles (
    id       TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug     VARCHAR(30) NOT NULL UNIQUE,      -- what the PHP code checks
    name     VARCHAR(60) NOT NULL,             -- what people see
    category ENUM('leadership', 'administration', 'teaching', 'parent') NOT NULL
) ENGINE=InnoDB;

INSERT INTO roles (slug, name, category) VALUES
    ('principal',  'Principal',         'leadership'),
    ('deputy',     'Deputy Principal',  'leadership'),
    ('admissions', 'Admissions Office', 'administration'),
    ('fees',       'Fees Office',       'administration'),
    ('teacher',    'Teacher',           'teaching'),
    ('parent',     'Parent / Guardian', 'parent');

-- Everyone who can log in. Students do not log in.
-- When someone leaves, set is_active = 0 instead of deleting them, so that
-- their past attendance, results and payment records keep an author.
CREATE TABLE users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name    VARCHAR(60)  NOT NULL,
    last_name     VARCHAR(60)  NOT NULL,
    email         VARCHAR(190) NOT NULL UNIQUE,
    phone         VARCHAR(20)  NULL,
    password_hash VARCHAR(255) NOT NULL,       -- password_hash() output, never plain text
    is_active     TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at DATETIME     NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- One person can hold several roles, e.g. a teacher who is also a parent.
CREATE TABLE user_roles (
    user_id INT UNSIGNED     NOT NULL,
    role_id TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (role_id) REFERENCES roles (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- School structure
-- ---------------------------------------------------------------------------

CREATE TABLE academic_years (
    id         SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(20) NOT NULL UNIQUE,    -- '2027'
    start_date DATE NOT NULL,
    end_date   DATE NOT NULL,
    CHECK (end_date > start_date)
) ENGINE=InnoDB;

CREATE TABLE terms (
    id               SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_year_id SMALLINT UNSIGNED NOT NULL,
    name             VARCHAR(20) NOT NULL,     -- 'Term 1'
    start_date       DATE NOT NULL,
    end_date         DATE NOT NULL,
    UNIQUE (academic_year_id, name),
    FOREIGN KEY (academic_year_id) REFERENCES academic_years (id),
    CHECK (end_date > start_date)
) ENGINE=InnoDB;

-- Classes are permanent; who is in them each year is stored in enrollments.
CREATE TABLE classes (
    id               SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(40) NOT NULL,             -- 'Grade 7'
    stream           VARCHAR(30) NOT NULL DEFAULT '',  -- 'East', or empty if there is one stream
    class_teacher_id INT UNSIGNED NULL,
    UNIQUE (name, stream),
    FOREIGN KEY (class_teacher_id) REFERENCES users (id)
) ENGINE=InnoDB;

CREATE TABLE subjects (
    id   SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(10) NOT NULL UNIQUE,          -- 'MATH'
    name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB;

-- Who teaches which subject to which class. Use it to decide whose results
-- a teacher may enter.
CREATE TABLE teaching_assignments (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_year_id SMALLINT UNSIGNED NOT NULL,
    class_id         SMALLINT UNSIGNED NOT NULL,
    subject_id       SMALLINT UNSIGNED NOT NULL,
    teacher_id       INT UNSIGNED      NOT NULL,
    UNIQUE (academic_year_id, class_id, subject_id),
    FOREIGN KEY (academic_year_id) REFERENCES academic_years (id),
    FOREIGN KEY (class_id)         REFERENCES classes (id),
    FOREIGN KEY (subject_id)       REFERENCES subjects (id),
    FOREIGN KEY (teacher_id)       REFERENCES users (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- Students (admissions office)
-- ---------------------------------------------------------------------------

CREATE TABLE students (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admission_no   VARCHAR(20) NOT NULL UNIQUE,
    first_name     VARCHAR(60) NOT NULL,
    middle_name    VARCHAR(60) NULL,
    last_name      VARCHAR(60) NOT NULL,
    gender         ENUM('male', 'female') NOT NULL,
    date_of_birth  DATE NOT NULL,
    admission_date DATE NOT NULL,
    status         ENUM('active', 'suspended', 'transferred', 'graduated', 'withdrawn') NOT NULL DEFAULT 'active',
    photo_path     VARCHAR(255) NULL,
    medical_notes  TEXT NULL,                  -- sensitive: show only to staff who need it
    admitted_by    INT UNSIGNED NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (last_name, first_name),
    FOREIGN KEY (admitted_by) REFERENCES users (id)
) ENGINE=InnoDB;

-- Which children a parent may see in the portal. Every parent page must
-- check this table before showing a student's data.
CREATE TABLE parent_student (
    parent_id          INT UNSIGNED NOT NULL,
    student_id         INT UNSIGNED NOT NULL,
    relationship       ENUM('mother', 'father', 'guardian', 'other') NOT NULL,
    is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (parent_id, student_id),
    FOREIGN KEY (parent_id)  REFERENCES users (id),
    FOREIGN KEY (student_id) REFERENCES students (id)
) ENGINE=InnoDB;

-- A student's class for each year. Keeps history when they move up.
CREATE TABLE enrollments (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id       INT UNSIGNED      NOT NULL,
    academic_year_id SMALLINT UNSIGNED NOT NULL,
    class_id         SMALLINT UNSIGNED NOT NULL,
    UNIQUE (student_id, academic_year_id),     -- one class per year
    INDEX (class_id, academic_year_id),        -- class lists
    FOREIGN KEY (student_id)       REFERENCES students (id),
    FOREIGN KEY (academic_year_id) REFERENCES academic_years (id),
    FOREIGN KEY (class_id)         REFERENCES classes (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- Attendance and results (teachers)
-- ---------------------------------------------------------------------------

CREATE TABLE attendance (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id      INT UNSIGNED      NOT NULL,
    class_id        SMALLINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    status          ENUM('present', 'absent', 'late', 'excused') NOT NULL,
    remarks         VARCHAR(255) NULL,
    marked_by       INT UNSIGNED NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (student_id, attendance_date),      -- one mark per day
    INDEX (class_id, attendance_date),         -- daily register
    FOREIGN KEY (student_id) REFERENCES students (id),
    FOREIGN KEY (class_id)   REFERENCES classes (id),
    FOREIGN KEY (marked_by)  REFERENCES users (id)
) ENGINE=InnoDB;

CREATE TABLE exams (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    term_id      SMALLINT UNSIGNED NOT NULL,
    name         VARCHAR(60) NOT NULL,         -- 'Mid-term', 'End of term'
    is_published TINYINT(1) NOT NULL DEFAULT 0, -- parents see results only when this is 1
    UNIQUE (term_id, name),
    FOREIGN KEY (term_id) REFERENCES terms (id)
) ENGINE=InnoDB;

CREATE TABLE results (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    exam_id     INT UNSIGNED      NOT NULL,
    student_id  INT UNSIGNED      NOT NULL,
    subject_id  SMALLINT UNSIGNED NOT NULL,
    marks       DECIMAL(5,2) NOT NULL,         -- percentage, 0 to 100
    remarks     VARCHAR(255) NULL,
    recorded_by INT UNSIGNED NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (exam_id, student_id, subject_id),
    FOREIGN KEY (exam_id)     REFERENCES exams (id),
    FOREIGN KEY (student_id)  REFERENCES students (id),
    FOREIGN KEY (subject_id)  REFERENCES subjects (id),
    FOREIGN KEY (recorded_by) REFERENCES users (id),
    CHECK (marks BETWEEN 0 AND 100)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------------
-- Fees (fees office). Amounts are in KES.
-- Balance = total of fee_charges minus total of fee_payments for the student.
-- ---------------------------------------------------------------------------

CREATE TABLE fee_charges (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  INT UNSIGNED      NOT NULL,
    term_id     SMALLINT UNSIGNED NOT NULL,
    description VARCHAR(100)  NOT NULL,        -- 'Tuition', 'Lunch', 'Transport'
    amount      DECIMAL(10,2) NOT NULL,
    created_by  INT UNSIGNED  NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, term_id, description), -- prevents charging twice
    FOREIGN KEY (student_id) REFERENCES students (id),
    FOREIGN KEY (term_id)    REFERENCES terms (id),
    FOREIGN KEY (created_by) REFERENCES users (id),
    CHECK (amount > 0)
) ENGINE=InnoDB;

CREATE TABLE fee_payments (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id  INT UNSIGNED  NOT NULL,
    amount      DECIMAL(10,2) NOT NULL,
    method      ENUM('mpesa', 'bank', 'cash', 'cheque') NOT NULL,
    reference   VARCHAR(60) NULL,              -- M-Pesa code, bank slip or cheque number
    paid_on     DATE NOT NULL,
    received_by INT UNSIGNED NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (method, reference),                 -- not unique: one payment may cover siblings
    FOREIGN KEY (student_id)  REFERENCES students (id),
    FOREIGN KEY (received_by) REFERENCES users (id),
    CHECK (amount > 0)
) ENGINE=InnoDB;
