import app from 'flarum/forum/app';
import type Mithril from 'mithril';

/**
 * 🚨 BINARY UNITS, because that is what every one of these sources reports.
 *
 * Docker says GiB, cgroup v2 counts pages, /proc counts pages, and a backup is
 * a file on disk. Dividing by 1000 would put a number on screen that disagrees
 * with `docker stats` and `ls -lh` on the same machine — and an operator who
 * catches the panel contradicting their own terminal believes the panel
 * exactly once.
 *
 * One copy, shared. It was two for a while — the status page and the backups
 * panel each had their own — which is the shape where a rounding fix lands in
 * one of them and the two surfaces start quietly disagreeing about the size of
 * the same thing.
 */
export function bytes(n: number): string {
  const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
  let i = 0;

  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i++;
  }

  return (i === 0 ? String(n) : n.toFixed(n >= 10 ? 0 : 1)) + ' ' + units[i];
}

/**
 * A span of seconds, said the way a person would.
 *
 * 🚨 Rounded to the unit that matters and never more precise than that. "2h
 * 14m" is a playtime; "2 hours, 14 minutes and 6 seconds" is a stopwatch
 * reading, and nobody comparing themselves against a leaderboard cares about
 * the seconds. Below an hour, minutes are the whole answer.
 *
 * 🚨 Built from translated units rather than hardcoded letters, because "h"
 * and "m" are English abbreviations — they read as nothing in most languages,
 * and this string appears next to somebody's name on their own profile.
 */
export function duration(seconds: number): Mithril.Children {
  const total = Math.max(0, Math.floor(seconds));
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);

  if (hours === 0) {
    return app.translator.trans('ernestdefoe-garrison.forum.duration.minutes', { count: minutes });
  }

  if (minutes === 0) {
    return app.translator.trans('ernestdefoe-garrison.forum.duration.hours', { count: hours });
  }

  return app.translator.trans('ernestdefoe-garrison.forum.duration.both', {
    hours,
    minutes,
  });
}

/**
 * 🚨 The server's state, through a CLOSED set.
 *
 * The state is whatever the agent reported, stored verbatim. Today's agent
 * normalises to these six, but an older or hand-rolled agent can send anything,
 * and interpolating it straight into a key printed the raw
 * `ernestdefoe-garrison.forum.state.paused` on the card, the page and the
 * sidebar. Anything outside the set reads as "Unknown", which is the truth.
 */
const STATES = ['running', 'stopped', 'starting', 'stopping', 'crashed', 'unknown'];

export function stateLabel(state: string | null): Mithril.Children {
  return app.translator.trans(`ernestdefoe-garrison.forum.state.${state && STATES.includes(state) ? state : 'unknown'}`, {});
}

/**
 * A translation, or null when the locale has no such key — for keys composed
 * from data (a game id, a driver name) where a miss must render NOTHING rather
 * than the key. Flarum's translator hands back the id itself on a miss.
 */
export function transOrNull(key: string, params: Record<string, unknown> = {}): Mithril.Children | null {
  // A missing key comes back as the key itself (a string), a found one as vnodes.
  const out: unknown = app.translator.trans(key, params);

  return out === key ? null : (out as Mithril.Children);
}

/**
 * How the agent runs the server, in words. The three drivers are named in the
 * locale; an id the locale does not know (a future driver) is shown as the
 * identifier it is, never as a translation key.
 */
export function driverLabel(driver: string | null): Mithril.Children | null {
  if (!driver) return null;

  return transOrNull(`ernestdefoe-garrison.forum.driver.${driver}`) || driver;
}
