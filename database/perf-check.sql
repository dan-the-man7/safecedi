-- Load check and query plans
--
-- OWNER: M2 (Data & Backend Core). Fills the tables with enough rows that
-- MySQL stops guessing, then shows the plan for the three queries the site
-- runs most often.
--
-- Run it against the TEST database, never a real one, because it inserts
-- 2,000 fake submissions:
--   mysql -u root -p safecedi_test < database/perf-check.sql > docs/perf-check.txt
--
-- An EXPLAIN on empty tables is worthless. With a handful of rows MySQL
-- scans everything no matter what indexes exist, because a scan is genuinely
-- the cheapest plan, so the output would say nothing about how the site
-- behaves once people are using it.
SET NAMES utf8mb4;
-- A plain table of digits, cross joined to make 2,000 rows. It is a regular
-- table and not a temporary one, because MySQL 5.6 will not let the same
-- temporary table appear twice in one query.
DROP TABLE IF EXISTS perf_numbers;
CREATE TABLE perf_numbers (i INT NOT NULL) ENGINE = InnoDB;
INSERT INTO perf_numbers (i)
VALUES (0),
(1),
(2),
(3),
(4),
(5),
(6),
(7),
(8),
(9);
-- 2,000 submissions spread one minute apart, so the date filters have a real
-- range to work with.
INSERT INTO submissions (raw_text, sender_number, ip_hash, submitted_at)
SELECT CONCAT(
    'Load check message ',
    (a.i * 1000) + (b.i * 100) + (c.i * 10) + d.i
  ),
  CONCAT(
    '02',
    LPAD(
      (a.i * 1000) + (b.i * 100) + (c.i * 10) + d.i,
      8,
      '0'
    )
  ),
  SHA2(CONCAT('load-check-ip-', a.i), 256),
  DATE_SUB(
    NOW(),
    INTERVAL ((a.i * 1000) + (b.i * 100) + (c.i * 10) + d.i) MINUTE
  )
FROM perf_numbers a,
  perf_numbers b,
  perf_numbers c,
  perf_numbers d
LIMIT 2000;
-- One verdict each. The band is spread across all four so the wall filter is
-- actually selective rather than matching every row.
INSERT INTO verdicts (submission_id, score, band, engine_version)
SELECT s.id,
  (s.id % 100),
  ELT(
    (s.id % 4) + 1,
    'looks_safe',
    'unclear',
    'suspicious',
    'dangerous'
  ),
  'load-check'
FROM submissions s
WHERE s.raw_text LIKE 'Load check message %';
-- Two signals per verdict, pointing at real rules.
INSERT INTO verdict_signals (
    verdict_id,
    rule_id,
    weight_contributed,
    matched_text
  )
SELECT v.id,
  r.id,
  r.weight,
  'load check match'
FROM verdicts v
  JOIN rules r ON r.id <= 2
WHERE v.engine_version = 'load-check';
SELECT 'rows now loaded' AS stage,
  (
    SELECT COUNT(*)
    FROM submissions
  ) AS submissions,
  (
    SELECT COUNT(*)
    FROM verdicts
  ) AS verdicts,
  (
    SELECT COUNT(*)
    FROM verdict_signals
  ) AS signals;
-- ---------------------------------------------------------------------
-- Query 1, the scam wall list. Every visit to the wall runs this.
-- ---------------------------------------------------------------------
-- No date filter, because that is the page people land on and it is the
-- slowest shape. The hints are explained in queries.php: without them the
-- optimiser sorts every flagged row to find twenty.
SELECT '--- 1. scam wall list ---' AS plan;
EXPLAIN
SELECT STRAIGHT_JOIN s.id,
  s.raw_text,
  s.submitted_at,
  v.score,
  v.band
FROM submissions s FORCE INDEX (idx_submissions_submitted_at)
  JOIN verdicts v ON v.submission_id = s.id
WHERE v.band IN ('suspicious', 'dangerous')
ORDER BY s.submitted_at DESC
LIMIT 20 OFFSET 0;
-- ---------------------------------------------------------------------
-- Query 2, the same filters counted for the pager. It runs on every wall
-- visit too, so it is as hot as the list itself.
-- ---------------------------------------------------------------------
SELECT '--- 2. scam wall count ---' AS plan;
EXPLAIN
SELECT COUNT(*)
FROM verdicts v
WHERE v.band IN ('suspicious', 'dangerous');
-- ---------------------------------------------------------------------
-- Query 3, a reporter's trust score. Read whenever a report is shown or a
-- crowd signal is weighed.
-- ---------------------------------------------------------------------
SELECT '--- 3. reporter trust ---' AS plan;
EXPLAIN
SELECT COUNT(*) AS votes,
  SUM(
    CASE
      WHEN v.agrees = 1 THEN 1
      ELSE 0
    END
  ) AS agreed
FROM report_votes v
  JOIN reports r ON r.id = v.report_id
WHERE r.user_id = 1
  AND v.user_id <> r.user_id;
-- Clean up the helper table. The 2,000 fake rows stay, because the demo seed
-- needs a populated wall. Reload the schema to clear them.
DROP TABLE perf_numbers;