-- A payee's payouts can be categorised: e.g. the cleaner's pay is a "cleaning" expense, not a
-- generic "salary". Defaults to salary so existing behaviour is unchanged.
ALTER TABLE payees
    ADD COLUMN category VARCHAR(40) NOT NULL DEFAULT 'salary' AFTER role;
