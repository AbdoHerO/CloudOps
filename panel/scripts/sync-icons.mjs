// Copies the Lucide icons the panel uses (ISC licence) into resources/icons, keeping only the
// inner shapes: <x-icon> wraps them in one <svg> with the panel's sizing. Run after changing the
// list: `node scripts/sync-icons.mjs`. The copies are committed; the server needs no npm for icons.
import { readFileSync, writeFileSync, readdirSync, unlinkSync } from 'node:fs';

const icons = [
    'activity', 'archive', 'arrow-left', 'arrow-right', 'arrow-up-right', 'badge-check', 'box', 'check', 'chevron-down',
    'chevron-right', 'circle-alert', 'circle-check', 'circle-x', 'clock', 'cloud', 'copy', 'cpu', 'database',
    'download', 'ellipsis', 'external-link', 'eye', 'eye-off', 'file', 'file-archive', 'file-code', 'file-image',
    'file-plus', 'file-text', 'folder', 'folder-open', 'folder-plus', 'git-branch', 'globe', 'hard-drive',
    'history', 'house', 'info', 'key-round', 'layers', 'layout-dashboard', 'link', 'list-checks', 'lock',
    'log-out', 'menu', 'memory-stick', 'pencil', 'play', 'plus', 'refresh-cw', 'rocket', 'rotate-ccw',
    'scroll-text', 'search', 'server', 'settings', 'shield', 'shield-check', 'sparkles', 'square-terminal',
    'trash-2', 'triangle-alert', 'unlink', 'upload', 'user', 'users', 'workflow', 'x', 'zap', 'move',
    'scissors', 'clipboard', 'save', 'undo-2', 'calendar-clock', 'gauge', 'network', 'at-sign', 'pause',
    'shield-alert', 'file-up', 'folder-up', 'code', 'mail', 'package', 'wand-sparkles', 'circle-dashed', 'loader-circle',
    'user-plus', 'user-minus', 'arrow-right-left', 'cloud-upload', 'cloud-download', 'cloud-off', 'hard-drive-download',
    'app-window', 'hexagon', 'circle-play',
];
const src = 'node_modules/lucide-static/icons';
for (const old of readdirSync('resources/icons')) {
    if (old.endsWith('.svg')) unlinkSync(`resources/icons/${old}`);
}
for (const name of icons) {
    const svg = readFileSync(`${src}/${name}.svg`, 'utf8');
    const inner = svg.replace(/<!--[\s\S]*?-->/g, '').replace(/^[\s\S]*?<svg[^>]*>/, '').replace(/<\/svg>\s*$/, '');
    writeFileSync(`resources/icons/${name}.svg`, inner.split('\n').map((l) => l.trim()).filter(Boolean).join('') + '\n');
}
writeFileSync('resources/icons/LICENSE', 'Icons from Lucide (https://lucide.dev), ISC License, Copyright (c) Lucide Contributors.\n');
console.log(`${icons.length} icons`);
