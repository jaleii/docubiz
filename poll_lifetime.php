<?php
/**
 * The poll lifetime uses the database's clock and stored creation instant.
 * The SQL expressions below require communication_posts to be aliased as p.
 */
const DBZ_POLL_LIFETIME_SECONDS = 86400;

function dbzPollTimeRemainingSql(): string
{
    return '(UNIX_TIMESTAMP(p.created_at) + ' . DBZ_POLL_LIFETIME_SECONDS
        . ' - UNIX_TIMESTAMP(CURRENT_TIMESTAMP(6)))';
}

function dbzPollOpenSql(): string
{
    return '(' . dbzPollTimeRemainingSql() . ' > 0)';
}

function dbzPollRemainingMsSql(): string
{
    return 'GREATEST(0, FLOOR(' . dbzPollTimeRemainingSql() . ' * 1000))';
}
