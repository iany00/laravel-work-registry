-- Store a serialized completion callback. Only allowed before seal(), so the
-- callback is always in place before the run is able to finish.
-- ARGV: field, payload, ttl
-- Returns: 1 stored, 0 run already sealed, -1 run missing
if redis.call('EXISTS', run) == 0 then
    return -1
end
if redis.call('HGET', run, 'status') ~= 'running' then
    return 0
end

redis.call('HSET', run, ARGV[1], ARGV[2])
touch(ARGV[3])

return 1
