-- Register a unit BEFORE its job is pushed to the queue.
-- ARGV: member (`<bucket>:<unitId>`), bucket, ttl
-- Returns: 1 registered, 0 already pending, -1 run missing, -2 run finished, -3 run cancelled
if redis.call('EXISTS', run) == 0 then
    return -1
end
if redis.call('HEXISTS', run, 'finalized_at') == 1 then
    return -2
end
if redis.call('HEXISTS', run, 'cancelled_at') == 1 then
    return -3
end
if redis.call('SADD', units, ARGV[1]) == 0 then
    return 0
end

redis.call('HINCRBY', run, 'pending', 1)
redis.call('HINCRBY', run, 'registered', 1)
redis.call('HINCRBY', run, 'pending:' .. ARGV[2], 1)
touch(ARGV[3])

return 1
