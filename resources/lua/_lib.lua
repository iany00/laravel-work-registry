-- Shared prelude, prepended to every script by Iany00\WorkRegistry\Store\Scripts.
--
-- Every run lives in exactly three keys that share the `{runId}` hash tag, so they
-- always land in the same Redis Cluster slot and every script declares all of them:
--   KEYS[1]  run        hash  metadata, counters, status, `pending:<bucket>` counters
--   KEYS[2]  units      set   members `<bucket>:<unitId>` still pending, plus `#seal`
--   KEYS[3]  processed  set   members `<bucket>:<objectId>` already counted
local run, units, processed = KEYS[1], KEYS[2], KEYS[3]

local SEAL = '#seal'

local function touch(ttl)
    for i = 1, #KEYS do
        redis.call('EXPIRE', KEYS[i], ttl)
    end
end

-- Called by whoever drained the last pending unit. HSETNX is the exactly-once
-- token: only one caller can ever set `finalized_at`, so only one caller gets a
-- status back and dispatches the completion callback.
local function finalize(now, retain)
    if redis.call('HSETNX', run, 'finalized_at', now) == 0 then
        return false
    end

    local status = 'completed'
    if redis.call('HEXISTS', run, 'cancelled_at') == 1 then
        status = 'cancelled'
    elseif tonumber(redis.call('HGET', run, 'failed') or '0') > 0 then
        status = 'completed_with_errors'
    end

    redis.call('HSET', run, 'status', status)
    touch(retain)

    return status
end
