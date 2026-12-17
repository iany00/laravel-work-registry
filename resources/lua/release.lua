-- Release a unit after its FINAL outcome; when it was the last one, finalize the
-- run. Removing, checking and finalizing happen in one atomic step: there is no
-- window where two workers can both observe "empty".
-- ARGV: member, bucket ('' for the seal), outcome (completed|failed|sealed), now, ttl, retain
-- Returns: {0, ''} not pending (duplicate event, expired run), {1, ''} released,
--          {2, status, run hash} released and finalized: the snapshot travels in the same atomic reply
if redis.call('EXISTS', run) == 0 or redis.call('SREM', units, ARGV[1]) == 0 then
    return {0, ''}
end

local pending = redis.call('HINCRBY', run, 'pending', -1)
local outcome = ARGV[3]

if ARGV[2] ~= '' then
    redis.call('HINCRBY', run, 'pending:' .. ARGV[2], -1)
end

if outcome == 'completed' or outcome == 'failed' then
    redis.call('HINCRBY', run, outcome, 1)
elseif outcome == 'sealed' then
    redis.call('HSET', run, 'sealed_at', ARGV[4])
    if redis.call('HGET', run, 'status') == 'running' then
        redis.call('HSET', run, 'status', 'sealed')
    end
end

if pending > 0 then
    touch(ARGV[5])
    return {1, ''}
end

local status = finalize(ARGV[4], ARGV[6])
if not status then
    return {1, ''}
end

return {2, status, redis.call('HGETALL', run)}
