import fs from 'node:fs';
import net from 'node:net';

export const dynamic = 'force-dynamic';

// Each attempt must be refused, except the two the website is allowed: its own folder and its
// private /tmp. The answer names the error code only.
function attempt(fn) {
  try {
    fn();
    return 'allowed';
  } catch (e) {
    return 'refused:' + (e.code || 'error');
  }
}

function connect(path) {
  return new Promise((resolve) => {
    const s = net.createConnection(path);
    const done = (r) => { s.destroy(); resolve(r); };
    s.on('connect', () => done('allowed'));
    s.on('error', (e) => done('refused:' + (e.code || 'error')));
    setTimeout(() => done('refused:timeout'), 2000);
  });
}

export async function GET(request) {
  const other = (new URL(request.url).searchParams.get('other') || 'none').replace(/[^a-z0-9-]/g, '');
  const result = {
    user: process.getuid(),
    write_etc: attempt(() => fs.writeFileSync('/etc/cloudops-probe', 'x')),
    write_usr_local: attempt(() => fs.writeFileSync('/usr/local/cloudops-probe', 'x')),
    write_var_tmp: attempt(() => fs.writeFileSync('/var/tmp/cloudops-probe', 'x')),
    read_shadow: attempt(() => fs.readFileSync('/etc/shadow')),
    list_root_home: attempt(() => fs.readdirSync('/root')),
    list_other_website: attempt(() => fs.readdirSync('/srv/cloudops/apps/' + other)),
    read_other_env: attempt(() => fs.readFileSync('/srv/cloudops/apps/' + other + '/shared/.env')),
    list_agent_state: attempt(() => fs.readdirSync('/var/lib/cloudops')),
    agent_socket: await connect('/run/cloudops/agent.sock'),
    write_private_tmp: attempt(() => fs.writeFileSync('/tmp/cloudops-probe', 'x')),
    write_own_folder: attempt(() => fs.writeFileSync(process.cwd() + '/.next/cache/cloudops-probe', 'x')),
  };
  return Response.json(result);
}
