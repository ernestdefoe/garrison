import app from 'flarum/admin/app';

/**
 * The admin panel's data, read from Garrison's JSON:API resources and flattened
 * into plain rows.
 *
 * 🚨 Plain rows, in the shape garrison-pro's admin components read through the
 * slots (`servers`, `schedules`, `identities`, `agent`): numeric ids and the
 * same camelCase keys the old admin endpoint sent. Pro renders from these; it
 * does not use the store.
 */

export interface AgentRow {
  id: number;
  name: string;
  version: string | null;
  os: string | null;
  arch: string | null;
  drivers: string[];
  lastSeenAt: string | null;
  late: boolean;
  serverCount: number;
  /** The same count, under the key older garrison-pro builds read. */
  servers: number;
}

export interface ServerRow {
  id: number;
  agentId: number;
  ref: string;
  name: string;
  game: string | null;
  gameName: string | null;
  driver: string | null;
  state: string | null;
  health: string | null;
  iconUrl: string | null;
  isPublic: boolean;
  autoRemediate: boolean;
  needsAttention: boolean;
  backupEveryHours: number;
  joinGroupId: number | null;
  joinAddress: string | null;
  joinPassword: string | null;
  joinCode: string | null;
  canFetchLogo: boolean;
}

export interface IncidentRow {
  id: number;
  serverId: number;
  status: string;
  cause: string;
  restarts: number;
  startedAt: string | null;
  resolvedAt: string | null;
  actions: Array<{ what: string; at?: string }>;
}

export interface ScheduleRow {
  id: number;
  serverId: number;
  [key: string]: unknown;
}

export interface IdentityRow {
  id: number;
  serverId: number;
  player: string;
  verified: boolean;
  userId: number | null;
  username: string | null;
  displayName: string | null;
  since: string | null;
}

export interface AdminData {
  agents: AgentRow[];
  servers: ServerRow[];
  incidents: IncidentRow[];
  schedules: ScheduleRow[];
  identities: IdentityRow[];
}

/** The server settings an operator owns, as the resource names them. */
export type ServerChanges = Partial<
  Pick<ServerRow, 'name' | 'joinAddress' | 'joinPassword' | 'joinCode' | 'isPublic' | 'autoRemediate' | 'backupEveryHours' | 'joinGroupId'>
> & { clearAttention?: boolean };

interface Resource {
  id: string;
  attributes: Record<string, unknown>;
}

const api = (path: string) => app.forum.attribute<string>('apiUrl') + path;

function rows<T>(document: { data: Resource[] }): T[] {
  return document.data.map((r) => ({ ...r.attributes, id: Number(r.id) }) as T);
}

interface Page {
  data: Resource[];
  links?: { next?: string };
}

/**
 * Every row of a resource, page by page, so a list longer than one page is
 * never cut short; or only the first page, for "the latest N".
 */
function list<T>(type: string, limit: number, everyPage = true): Promise<T[]> {
  const fetchFrom = (url: string, got: T[]): Promise<T[]> =>
    app.request<Page>({ method: 'GET', url }).then((doc) => {
      const all = got.concat(rows<T>(doc));

      return everyPage && doc.links?.next ? fetchFrom(doc.links.next, all) : all;
    });

  return fetchFrom(api(`/${type}?page[limit]=${limit}`), []);
}

export function loadAdminData(): Promise<AdminData> {
  return Promise.all([
    list<AgentRow>('garrison-agents', 200),
    list<ServerRow>('garrison-servers', 500),
    list<IncidentRow>('garrison-incidents', 25, false),
    list<ScheduleRow>('garrison-schedules', 500),
    list<IdentityRow>('garrison-identities', 500),
  ]).then(([agents, servers, incidents, schedules, identities]) => ({
    agents: agents.map((a) => ({ ...a, servers: a.serverCount })),
    servers,
    incidents,
    schedules,
    identities,
  }));
}

/** Pair a host; resolves to its name and the token, shown exactly once. */
export function pairHost(name: string): Promise<{ name: string; token: string }> {
  return app
    .request<{ data: Resource }>({
      method: 'POST',
      url: api('/garrison-agents'),
      body: { data: { type: 'garrison-agents', attributes: { name } } },
    })
    .then((doc) => ({ name: String(doc.data.attributes.name), token: String(doc.data.attributes.token) }));
}

export function unpairHost(agent: AgentRow): Promise<unknown> {
  return app.request({ method: 'DELETE', url: api(`/garrison-agents/${agent.id}`) });
}

export function saveServer(server: ServerRow, changes: ServerChanges): Promise<unknown> {
  return app.request({
    method: 'PATCH',
    url: api(`/garrison-servers/${server.id}`),
    body: { data: { type: 'garrison-servers', id: String(server.id), attributes: changes } },
  });
}

/** One server's current image, read back after a queued fetch. */
export function iconOf(server: ServerRow): Promise<string | null> {
  return app
    .request<{ data: Resource }>({ method: 'GET', url: api(`/garrison-servers/${server.id}`) })
    .then((doc) => (doc.data.attributes.iconUrl as string | null) ?? null);
}
