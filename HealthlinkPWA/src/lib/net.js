// A query failure with no HTTP response — or a 5xx server failure — means
// "effectively offline" (no usable backend), as opposed to a real
// server-side answer (even 4xx validation/auth decisions must surface).
export const isNetDown = (e) => !!e && (!e.response || e.response.status >= 500)

// Queue-worthy failures: browser offline OR server unreachable/broken (e.g.
// local DB stopped while the OS still reports "online" and the API still
// answers 500s). Real HTTP answers below 500 must surface, never queue.
export const shouldQueueOffline = (e) => !navigator.onLine || isNetDown(e)
