-- Cancel a run: no new units can be registered and the seal is released, so the
-- run finishes (as `cancelled`) once in-flight units drain.
-- ARGV: now, ttl, retain
-- Returns: {-1, ''} missing, {0, ''} already finished, {first, ''} cancelled,
--          {first, 'cancelled', run hash} cancelled and finalized right away
if redis.call('EXISTS', run) == 0 then
    return {-1, ''}
end
if redis.call('HEXISTS', run, 'finalized_at') == 1 then
    return {0, ''}
end

local first = redis.call('HSETNX', run, 'cancelled_at', ARGV[1])
redis.call('HSET', run, 'status', 'cancelled')

local status = ''
if redis.call('SREM', units, SEAL) == 1 then
    redis.call('HSET', run, 'sealed_at', ARGV[1])
    if redis.call('HINCRBY', run, 'pending', -1) == 0 then
        status = finalize(ARGV[1], ARGV[3]) or ''
    end
end

if status == '' then
    touch(ARGV[2])

    return {first, ''}
end

return {first, status, redis.call('HGETALL', run)}
