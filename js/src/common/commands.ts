import app from 'flarum/common/app';

/** A command's outcome: the attributes of /api/garrison-commands/{id}, with its id. */
export interface CommandOutcome {
  id?: number;
  verb?: string;
  status: 'queued' | 'delivered' | 'done' | 'failed' | 'expired' | 'waiting' | 'unknown';
  errorCode?: string | null;
  errorMessage?: string | null;
  result?: unknown;
  completedAt?: string | null;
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
export function waitForCommand(id: number, { attempts = 45, everyMs = 2000 } = {}): Promise<CommandOutcome> {
  let left = attempts;

  return new Promise<CommandOutcome>((resolve) => {
    const tick = () => {
      app
        .request<{ data?: { id: string; attributes: Omit<CommandOutcome, 'id'> } }>({
          method: 'GET',
          url: app.forum.attribute<string>('apiUrl') + `/garrison-commands/${id}`,
        })
        .then((res) => {
          const c: CommandOutcome = res?.data ? { ...res.data.attributes, id: Number(res.data.id) } : { status: 'unknown' };

          if (c.status === 'done' || c.status === 'failed' || c.status === 'expired') return resolve(c);
          if (--left <= 0) return resolve({ status: 'waiting' });

          setTimeout(tick, everyMs);
        })
        .catch(() => resolve({ status: 'unknown' }));
    };

    setTimeout(tick, everyMs);
  });
}
