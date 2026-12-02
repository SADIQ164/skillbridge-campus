-- ============================================================================
-- SkillBridge Campus - Idempotent Initial Seed Data (Categories & Skills)
-- Safe for repeated imports: uses INSERT IGNORE and resolves category_id
-- dynamically by category_name rather than relying on fixed numeric IDs.
-- Preserves all existing student and administrator accounts.
-- NOTE: No Administrator account or credential is created here. Create the
-- initial Administrator via admin/setup_admin.php using ADMIN_BOOTSTRAP_KEY.
-- ============================================================================

USE `skillbridge_campus`;

INSERT IGNORE INTO `skill_categories` (`category_name`, `description`, `status`) VALUES
  ('Software & Web Development', 'Frontend, backend, mobile programming, and database design.', 'Active'),
  ('Design & Multimedia', 'Graphic design, UI/UX, photography, and video editing.', 'Active'),
  ('Academic & Productivity', 'Microsoft Office, data analysis, academic writing, and study skills.', 'Active'),
  ('Communication & Leadership', 'Public speaking, presentation coaching, and debate skills.', 'Active'),
  ('Engineering & Technical', 'CAD modeling, electronics prototyping, and technical tools.', 'Active');

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Web Development (HTML/CSS/JS)', 'Building responsive websites and interactive frontends.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Software & Web Development' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'PHP & MySQL Backend', 'Server-side web application development using PHP and MySQL.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Software & Web Development' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Python Programming', 'Foundational Python, scripting, and problem-solving.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Software & Web Development' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Graphic Design', 'Poster, branding, and visual layout using Canva, Photoshop, or Illustrator.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Design & Multimedia' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Photography', 'DSLR/mirrorless camera basics, framing, and lighting.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Design & Multimedia' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Video Editing', 'Cutting, color grading, and audio syncing for campus projects.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Design & Multimedia' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Microsoft Excel & Data Analysis', 'Formulas, pivot tables, charts, and spreadsheet automation.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Academic & Productivity' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Microsoft Word & PowerPoint', 'Structured academic formatting and clean slide decks.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Academic & Productivity' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'Public Speaking & Presentations', 'Overcoming stage fright, structuring speeches, and delivery.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Communication & Leadership' LIMIT 1;

INSERT IGNORE INTO `skills` (`category_id`, `skill_name`, `description`, `status`)
SELECT `category_id`, 'AutoCAD Basics', '2D technical drafting and introductory 3D CAD workflows.', 'Active'
FROM `skill_categories` WHERE `category_name` = 'Engineering & Technical' LIMIT 1;
