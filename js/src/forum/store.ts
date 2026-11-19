import app from 'flarum/forum/app';

import type { CommandOutcome, GarrisonServerRow } from './types';

/**
 * The single source every Garrison surface reads.
 *
 * 🚨 ONE poll for the whole page, no matter how many widgets are on it.
 *
 * A page can carry the status page, a sidebar widget, a Bespoke widget and a
 * Page Builder block at once. If each fetched its own data that is four
 * requests per render, and on a busy forum it is four per visitor — which is
 * the failure that once exhausted a database connection cap and 500'd a whole
 * forum. So: one module-level store, one in-flight request shared by every
 * caller, and components subscribe rather than fetch.
 */

/**
 * How often an open page re-reads the list. Every visitor on the discussion
 * list polls while the sidebar widget shows, so this is per-visitor load: a
 * command refreshes on its own two seconds after it is queued.
 */
const POLL_MS = 30000;

let servers: GarrisonServerRow[] = [];
let loaded = false;
let error: unknown = null;
let inflight: Promise<void> | null = null;
let timer: ReturnType<typeof setInterval> | null = null;
const listeners = new Set<() => void>();

function notify() {
  listeners.forEach((fn) => fn());
  m.redraw();
}

/**
 * Fetch once. Concurrent callers share the same promise rather than each
 * firing their own request — which is the entire point of this module.
 */
export function refresh(): Promise<void> {
  if (inflight) return inflight;

  inflight = app
    .request<{ data: GarrisonServerRow[] }>({ method: 'GET', url: app.forum.attribute<string>('apiUrl') + '/garrison/servers' })
    .then((res) => {
      servers = res && Array.isArray(res.data) ? res.data : [];
      loaded = true;
      error = null;
    })
    .catch((e) => {
      // 🚨 A failed poll must not blank the page. The last known state, marked
      // stale, is more useful than an empty panel — and an empty panel reads
      // as "no servers" rather than "could not reach the forum".
      error = e;
      loaded = true;
    })
    .then(() => {
      inflight = null;
      notify();
    });

  return inflight;
}

export function subscribe(fn: () => void): () => void {
  listeners.add(fn);

  if (!loaded) refresh();

  // Poll while anybody is watching, and stop the moment nobody is. A forum
  // tab left open overnight must not keep asking.
  if (!timer) {
    timer = setInterval(() => {
      if (document.hidden) return; // a background tab is not watching
      refresh();
    }, POLL_MS);
  }

  return () => {
    listeners.delete(fn);
    if (listeners.size === 0 && timer) {
      clearInterval(timer);
      timer = null;
    }
  };
}

export function all(): GarrisonServerRow[] {
  return servers;
}

/**
 * One server by id, or null while the first poll is still in flight.
 *
 * 🚨 Reads the SAME list, rather than fetching one server by id. A per-server
 * endpoint would be the obvious thing to add for a per-server page, and it
 * would mean two ways to read a server, gated separately — which is how one of
 * them ends up leaking a join password to somebody the other correctly refuses.
 * One payload, shaped once per actor, is the whole design of this store.
 */
export function byId(id: number | string): GarrisonServerRow | null {
  const n = Number(id);

  return servers.find((s) => s.id === n) || null;
}

export function isLoaded(): boolean {
  return loaded;
}

export function lastError(): unknown {
  return error;
}

/**
 * Queue a command. Returns the request promise so a caller can show its own
 * pending state; the store refreshes shortly after, because the agent has up
 * to a poll window to act and an immediate refetch would show the old state
 * and look like the button did nothing.
 */
export function command(serverId: number, verb: string, params: Record<string, unknown> = {}): Promise<{ data: { id: number; status: string } }> {
  return app
    .request<{ data: { id: number; status: string } }>({
      method: 'POST',
      url: app.forum.attribute<string>('apiUrl') + `/garrison/servers/${serverId}/command`,
      body: { verb, params },
    })
    .then((res) => {
      setTimeout(refresh, 2000);
      return res;
    });
}

/**
 * Wait for a queued command to finish, and say how it went.
 *
 * 🚨 Polling, because queueing returns "accepted" and nothing more. The agent
 * has up to a poll window to pick a command up, so a UI that treated 202 as
 * success would tell somebody their world had been restored at the moment
 * nothing had yet happened. For a restore — the one action here that cannot be
 * undone — that is the difference between a panel that reports and one that
 * guesses.
 *
 * Gives up after `attempts`, and a timeout resolves rather than rejects: the
 * command may well still succeed, and "we stopped watching" is a different and
 * more honest thing to say than "it failed".
 */
export function awaitCommand(id: number, { attempts = 45, everyMs = 2000 } = {}): Promise<CommandOutcome> {
  let left = attempts;

  return new Promise<CommandOutcome>((resolve) => {
    const tick = () => {
      app
        .request<{ data?: CommandOutcome }>({ method: 'GET', url: app.forum.attribute<string>('apiUrl') + `/garrison/commands/${id}` })
        .then((res) => {
          const c: CommandOutcome = res?.data ?? { status: 'unknown' };

          if (c.status === 'done' || c.status === 'failed' || c.status === 'expired') {
            refresh();
            return resolve(c);
          }

          if (--left <= 0) return resolve({ status: 'waiting' });

          setTimeout(tick, everyMs);
        })
        .catch(() => resolve({ status: 'unknown' }));
    };

    setTimeout(tick, everyMs);
  });
}
