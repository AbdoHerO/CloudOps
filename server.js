'use strict';
// CloudOps test application (public): plain node:http, no dependency.
const http = require('node:http');

const port = Number(process.env.PORT || 3000);
const server = http.createServer((req, res) => {
  const send = (status, body, type = 'application/json') => {
    res.writeHead(status, { 'content-type': type });
    res.end(typeof body === 'string' ? body : JSON.stringify(body));
  };
  if (req.url === '/health') return send(200, { ok: true, version: 'public', pid: process.pid });
  if (req.url === '/env') return send(200, { message: process.env.CLOUDOPS_TEST_MESSAGE || null });
  if (req.url === '/echo' && req.method === 'POST') {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => send(200, { method: 'POST', body: JSON.parse(body || 'null') }));
    return undefined;
  }
  if (req.url === '/') return send(200, 'CloudOps Node.js app public\n', 'text/plain; charset=utf-8');
  return send(404, { error: 'not found' });
});
server.listen(port)  // every interface: CloudOps must refuse this release;
process.on('SIGTERM', () => server.close(() => process.exit(0)));
