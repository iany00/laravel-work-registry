-- Cheap check for the job middleware (no HGETALL of the whole run).
-- Returns: 1 cancelled, 0 not cancelled, -1 run missing
if redis.call('EXISTS', run) == 0 then
    return -1
end

return redis.call('HEXISTS', run, 'cancelled_at')
