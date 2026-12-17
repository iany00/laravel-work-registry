-- Count an object once per run, no matter how many retries or duplicate jobs see it.
-- ARGV: member (`<bucket>:<objectId>`), bucket, ttl
-- Returns: 1 first time, 0 already counted (or run finished), -1 run missing
if redis.call('EXISTS', run) == 0 then
    return -1
end
if redis.call('HEXISTS', run, 'finalized_at') == 1 then
    return 0
end
if redis.call('SADD', processed, ARGV[1]) == 0 then
    return 0
end

redis.call('HINCRBY', run, 'processed', 1)
redis.call('HINCRBY', run, 'processed:' .. ARGV[2], 1)
touch(ARGV[3])

return 1
