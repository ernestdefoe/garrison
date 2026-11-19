/**
 * One server as /api/garrison/servers sends it (src/Api/ServerListRow.php).
 * Optional keys are absent, not empty, when the reader may not have them.
 */
export interface GarrisonServerRow {
  id: number;
  name: string;
  driver: string | null;
  state: string | null;
  detail: string | null;
  stale: boolean;
  playersOnline: number | null;
  playersNames: string[] | null;
  playersMax: number | null;
  runningSince: string | null;
  lastStatusAt: string | null;
  agentLate: boolean;
  health: string | null;
  healthSummary: string | null;
  needsAttention: boolean;
  autoRemediate: boolean;
  game: string | null;
  gameName: string | null;
  defaultPort: number | null;
  iconUrl: string | null;
  mark: string;
  monogram: string;

  cpuPercent?: number;
  memoryBytes?: number | null;
  memoryLimit?: number | null;
  statsSource?: string | null;
  statsApproximate?: boolean;

  healthChecks?: Array<{ name: string; detail: string; warn: boolean }>;
  backups?: Array<{ id: string; size: number; at: string; safety: boolean }>;
  offsite?: { configured: boolean; bucket: string | null; lastAt: string | null; lastOk: boolean; lastError: string | null };

  joinAddress?: string | null;
  joinPassword?: string | null;
  joinCode?: string | null;

  canControl: boolean;
  canConsole: boolean;
  canManage: boolean;
  canConfig: boolean;

  identity?: { player: string; verified: boolean; awaitingCode: boolean } | null;
  canLink?: boolean;
}

/** A command's outcome, as /api/garrison/commands/{id} sends it. */
export interface CommandOutcome {
  id?: number;
  verb?: string;
  status: 'queued' | 'delivered' | 'done' | 'failed' | 'expired' | 'waiting' | 'unknown';
  errorCode?: string | null;
  errorMessage?: string | null;
  result?: unknown;
  completedAt?: string | null;
}
