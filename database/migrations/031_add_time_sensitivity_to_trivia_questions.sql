-- Questions whose answer or fact can go out of date: current events, office holders, records,
-- rankings, upcoming plans. time_sensitive marks them, and expires_at is the first day the
-- question must no longer be asked. Expired questions are never picked, and the daily
-- RetireExpiredTriviaJob sets their status to retired. A time-sensitive question with no
-- expiry is never stored.
ALTER TABLE trivia_questions
    ADD COLUMN time_sensitive TINYINT(1) NOT NULL DEFAULT 0 AFTER confidence,
    ADD COLUMN expires_at DATE NULL AFTER time_sensitive,
    ADD INDEX idx_expires (status, expires_at);

-- The Sundance Film Festival moves from Park City to Boulder, Colorado for 2027: questions about
-- Park City's film festival stop being true then.
UPDATE trivia_questions
SET time_sensitive = 1, expires_at = '2027-01-01'
WHERE region_key LIKE 'utah%'
  AND (CONCAT(question, ' ', answer, ' ', fact) LIKE '%Sundance%' OR CONCAT(question, ' ', fact) LIKE '%film festival%');
