import app from 'flarum/forum/app';
import humanTime from 'flarum/common/helpers/humanTime';
import type Mithril from 'mithril';

import { bytes, driverLabel } from '../format';
import type { GarrisonServerRow } from '../types';

/** Pieces the status page's cards and the per-server page both draw. */

const tr = (key: string, params: Record<string, unknown> = {}) => app.translator.trans('ernestdefoe-garrison.forum.' + key, params);

/**
 * 🚨 The banner this product exists for. RUNNING and UNREADY is the failure
 * that went unnoticed for twenty hours because every dashboard showed green,
 * so it says in words that players cannot get in, above the facts. "Unknown"
 * is its own thing, never healthy: a green light meaning "nobody looked" is
 * worse than no light.
 *
 * The summary is the first failing check's name (chosen so on the agent, for
 * readers who see only the state), so it is not printed again beside a check
 * list that already holds it.
 *
 * 🚨 `key` only where the siblings are keyed (the server page): Mithril
 * refuses a fragment that mixes keyed and unkeyed children, and the card's
 * are unkeyed.
 */
export function healthBanner(s: GarrisonServerRow, running: boolean, key?: string): Mithril.Vnode | null {
  if (s.needsAttention) {
    return (
      <div className="GarrisonHealth GarrisonHealth--attention" key={key}>
        <strong>{tr('health.attention')}</strong>
        <span>{tr('health.attention_detail')}</span>
        {failingChecks(s)}
      </div>
    );
  }

  if (running && s.health === 'unready') {
    const duplicated = (s.healthChecks || []).some((c) => c.name === s.healthSummary);

    return (
      <div className="GarrisonHealth GarrisonHealth--unready" key={key}>
        <strong>{tr('health.unready')}</strong>
        {s.healthSummary && !duplicated ? <span>{s.healthSummary}</span> : null}
        {failingChecks(s)}
      </div>
    );
  }

  if (running && (s.health === 'unknown' || !s.health)) {
    return (
      <p className="GarrisonHealth GarrisonHealth--unknown" key={key}>
        {tr('health.unchecked')}
      </p>
    );
  }

  return null;
}

/** Failing probes: staff only (the API omits them for everybody else). */
export function failingChecks(s: GarrisonServerRow): Mithril.Vnode | null {
  if (!s.healthChecks || !s.healthChecks.length) return null;

  return (
    <ul className="GarrisonHealth-checks">
      {s.healthChecks.map((c, i) => (
        <li key={i}>
          <span className="GarrisonHealth-checkName">{c.name}</span>
          {c.detail ? <span className="GarrisonHealth-checkDetail">{c.detail}</span> : null}
        </li>
      ))}
    </ul>
  );
}

/**
 * 🚨 Players, CPU, memory and uptime ONLY while running: for a stopped server
 * they are a memory of when it was up, shown with a fact's confidence. Every
 * unknown fact is omitted, never drawn as an empty row.
 */
export function factRows(s: GarrisonServerRow, running: boolean): Mithril.Children[] {
  const players = s.playersOnline != null ? (s.playersMax ? `${s.playersOnline}/${s.playersMax}` : String(s.playersOnline)) : null;

  return [
    fact('players', running ? players : null),
    fact('cpu', running && s.cpuPercent != null ? `${s.cpuPercent}%` : null),
    fact('memory', running && s.memoryBytes != null ? bytes(s.memoryBytes) + (s.statsApproximate ? ' ≈' : '') : null),
    fact('uptime', running && s.runningSince ? humanTime(new Date(s.runningSince)) : null),
    fact('driver', driverLabel(s.driver)),
  ];
}

export function fact(key: string, value: Mithril.Children | null | undefined, prefix = 'fact.'): Mithril.Children {
  if (value === null || value === undefined || value === '') return null;

  return [<dt key={key + '-t'}>{tr(prefix + key)}</dt>, <dd key={key + '-d'}>{value}</dd>];
}

export function staleNote(s: GarrisonServerRow): Mithril.Children {
  return tr('stale', { when: s.lastStatusAt ? humanTime(new Date(s.lastStatusAt)) : '—' });
}
