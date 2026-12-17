-- Record that the completion callback reached the queue, so `inspect` can tell a
-- finished run whose callback was lost (crash between finalize and dispatch).
-- ARGV: now
if redis.call('EXISTS', run) == 1 then
    redis.call('HSET', run, 'callback_dispatched_at', ARGV[1])
end

return 1
