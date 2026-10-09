// Runs when the Next.js server starts (not during the build): this release exits at once, so
// its process never answers and the deployment stops before the switch.
export function register() {
  if (process.env.NEXT_PHASE === 'phase-production-build') return;
  if (process.env.NEXT_RUNTIME === 'nodejs') {
    console.error('cloudops fixture: exiting at startup on purpose');
    process.exit(3);
  }
}
