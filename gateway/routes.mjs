// Public route policy for Open Notebook 6590c0514ab57cfccad6b3a72ba63d6da474b164.
// A route outside this list has no upstream. Review additions against the pinned API.
const id = '[^/]+';
const record = '[a-zA-Z][a-zA-Z0-9_]*:[^/]+';
const rules = [];

function api(scope, methods, paths) {
  for (const path of paths) rules.push({ scope, methods: methods.split(' '), path: new RegExp(`^/api${path}$`) });
}

api('shared', 'GET HEAD', ['/config', '/auth/status', '/models', '/models/defaults', '/capabilities', '/languages', '/settings',
  '/transformations', `/transformations/${record}`, '/episode-profiles', `/episode-profiles/${id}`, '/speaker-profiles', `/speaker-profiles/${id}`]);
api('administration', 'GET HEAD', ['/providers', '/credentials', `/credentials/${id}`, `/credentials/by-provider/${id}`,
  '/transformations/default-prompt', '/models/providers', `/models/(?:discover|count|by-provider)/${id}`, `/embeddings/rebuild/${id}/status`]);
api('administration', 'POST', ['/credentials', '/models', '/models/sync', `/models/sync/${id}`, '/models/auto-assign', `/models/${record}/test`,
  `/credentials/${record}/(?:test|discover|register-models)`, '/credentials/migrate-from-(?:provider-config|env)', '/credentials/migrate-encryption',
  '/transformations', '/embeddings/rebuild', '/episode-profiles', '/speaker-profiles', `/episode-profiles/${id}/duplicate`, `/speaker-profiles/${id}/duplicate`]);
api('administration', 'PUT', ['/settings', '/models/defaults', '/transformations/default-prompt', `/transformations/${record}`,
  `/credentials/${record}`, `/episode-profiles/${id}`, `/speaker-profiles/${id}`]);
api('administration', 'DELETE', [`/models/${record}`, `/transformations/${record}`, `/credentials/${record}`,
  `/episode-profiles/${id}`, `/speaker-profiles/${id}`]);

api('course', 'GET HEAD', ['/notebooks', `/notebooks/${record}(?:/delete-preview)?`, '/recently-viewed', '/sources',
  `/sources/${record}`, `/sources/${record}/(?:status|download|insights)`, `/sources/${record}/chat/sessions(?:/${record})?`,
  '/notes', `/notes/${record}`, `/insights/${record}`, '/chat/sessions', `/chat/sessions/${record}`,
  '/commands/jobs', `/commands/jobs/${id}`, '/podcasts/episodes', `/podcasts/episodes/${record}(?:/audio)?`, `/podcasts/jobs/${id}`]);
api('course', 'POST', ['/notebooks', `/notebooks/${record}/sources/${record}`, '/sources', '/sources/json', '/sources/check-duplicates',
  `/sources/${record}/(?:retry|insights)`, `/sources/${record}/chat/sessions`, `/sources/${record}/chat/sessions/${record}/messages`,
  '/notes', `/insights/${record}/save-as-note`, '/chat/sessions', '/chat/execute', '/chat/execute/stream', '/chat/context',
  '/search', '/search/ask', '/search/ask/simple', '/transformations/execute', '/embed']);
api('course', 'PUT', [`/notebooks/${record}`, `/sources/${record}`, `/notes/${record}`, `/chat/sessions/${record}`, `/sources/${record}/chat/sessions/${record}`]);
api('course', 'DELETE', [`/notebooks/${record}`, `/notebooks/${record}/sources/${record}`, `/sources/${record}`, `/notes/${record}`, `/insights/${record}`,
  `/chat/sessions/${record}`, `/sources/${record}/chat/sessions/${record}`, `/commands/jobs/${id}`, `/podcasts/episodes/${record}`]);

export function classify(path, method) {
  if (method === 'POST' && /^\/api\/moodle\/quiz\/(?:list|read|generate|status|edit|regenerate|approve|options|publish)$/.test(path)) {
    return { target: 'moodle-quiz', scope: 'course' };
  }
  if (path === '/api/moodle/transformations/run' && method === 'POST') {
    return { target: 'moodle-transformation', scope: 'course' };
  }
  if (path === '/api/moodle/pdf/prepare' && method === 'POST') {
    return { target: 'moodle-pdf', scope: 'course' };
  }
  if (method === 'POST' && ['/api/moodle/media/prepare', '/api/moodle/media/status'].includes(path)) {
    return { target: 'moodle-media', scope: 'course' };
  }
  if (path.startsWith('/api/')) {
    const rule = rules.find(entry => entry.methods.includes(method) && entry.path.test(path));
    return rule && { target: path === '/api/auth/status' ? 'auth' : 'api', scope: rule.scope };
  }
  if (!['GET', 'HEAD'].includes(method)) return undefined;
  if (path === '/config') return { target: 'config', scope: 'shared' };
  if (/^\/(?:settings(?:\/(?:models|api-keys))?|transformations|advanced)$/.test(path)) {
    return { target: 'frontend', scope: 'administration', document: true };
  }
  if (/^\/(?:$|notebooks(?:\/[^/]+)?|sources(?:\/[^/]+)?|search|podcasts)$/.test(path)) {
    return { target: 'frontend', scope: 'course', document: true };
  }
  if (/^\/(?:_next\/(?:static\/[^/].*|image)|favicon\.ico|logo(?:-[a-z]+)?\.(?:png|svg))$/.test(path)) {
    return { target: 'frontend', scope: 'shared' };
  }
  return undefined;
}
