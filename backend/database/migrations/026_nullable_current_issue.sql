-- Deleting an explicitly configured current issue leaves the market unassigned.
-- The activity catalog excludes cleared issues; retained relational keys are private audit references.
ALTER TABLE runtime_issue_catalog_state MODIFY current_issue_number VARCHAR(32) NULL;
