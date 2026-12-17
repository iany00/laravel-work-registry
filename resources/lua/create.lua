-- Create a run holding one implicit root unit (`#seal`). The run cannot finish
-- until seal() releases it, no matter how fast the first units complete.
-- ARGV: id, name, meta (json), now, ttl
if redis.call('EXISTS', run) == 1 then
    return 0
end

redis.call('HSET', run,
    'id', ARGV[1], 'name', ARGV[2], 'meta', ARGV[3], 'status', 'running', 'created_at', ARGV[4],
    'pending', 1, 'registered', 0, 'completed', 0, 'failed', 0, 'processed', 0)
redis.call('SADD', units, SEAL)
touch(ARGV[5])

return 1
