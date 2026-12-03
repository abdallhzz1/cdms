import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const frontend = fileURLToPath(new URL('../', import.meta.url));
const production = process.argv.includes('--production');
const dist = process.argv.includes('--dist');
const root = production ? path.resolve(frontend, '..') : dist ? path.join(frontend, 'dist') : path.join(frontend, 'public');
const html = fs.readFileSync(path.join(dist || production ? root : frontend, 'index.html'), 'utf8');
const localFile = href => {
  const url = new URL(href, 'https://cdms.alfajrhealth.com');
  assert.equal(url.origin, 'https://cdms.alfajrhealth.com');
  const file = path.join(root, url.pathname);
  assert(fs.existsSync(file) && fs.statSync(file).size > 0, `Missing deployed branding asset: ${url.pathname}`);
  return fs.readFileSync(file);
};
const meta = name => {
  const tag = html.match(new RegExp(`<meta (?:property|name)="${name}" content="([^"]+)"`));
  assert(tag, `Missing static metadata: ${name}`);
  return tag[1];
};
function dimensions(data) {
  if (data.subarray(1, 4).toString() === 'PNG') return [data.readUInt32BE(16), data.readUInt32BE(20)];
  assert.equal(data.readUInt16BE(0), 0xffd8, 'Expected PNG or JPEG');
  for (let offset = 2; offset < data.length;) {
    assert.equal(data[offset++], 0xff);
    while (data[offset] === 0xff) offset++;
    const marker = data[offset++];
    const length = data.readUInt16BE(offset);
    if ([0xc0, 0xc1, 0xc2].includes(marker)) return [data.readUInt16BE(offset + 5), data.readUInt16BE(offset + 3)];
    offset += length;
  }
  throw new Error('Image dimensions not found');
}

assert(html.indexOf('property="og:image"') < html.indexOf('</head>'));
assert(meta('og:title').includes('HU CDMS'));
assert.equal(meta('application-name'), 'HU CDMS');
assert.equal(meta('apple-mobile-web-app-title'), 'HU CDMS');
assert.equal(meta('twitter:card'), 'summary_large_image');
assert(!html.includes('property="og:url"'), 'A global OG URL would replace shared deep-link identity');
assert.equal(meta('og:image'), meta('twitter:image'));
assert.equal(meta('og:image:type'), 'image/jpeg');
assert.deepEqual(dimensions(localFile(meta('og:image'))), [Number(meta('og:image:width')), Number(meta('og:image:height'))]);
assert.deepEqual(dimensions(localFile(meta('og:image'))), [1200, 630]);
for (const tag of html.matchAll(/<link\b[^>]*rel="(?:icon|apple-touch-icon|manifest)"[^>]*>/g)) {
  const href = tag[0].match(/href="([^"]+)"/);
  assert(href); localFile(href[1]);
}
assert.deepEqual(dimensions(localFile('/apple-touch-icon.png')), [180, 180]);
const ico = localFile('/favicon.ico');
assert.equal(ico.readUInt16LE(2), 1);
assert.equal(ico.readUInt16LE(4), 3);
const manifest = JSON.parse(localFile('/site.webmanifest').toString());
assert.equal(manifest.short_name, 'HU CDMS');
assert.equal(manifest.start_url, '/');
assert.equal(manifest.scope, '/');
assert.equal(manifest.id, '/');
assert.equal(manifest.display, 'standalone');
assert(manifest.icons.some(icon => icon.purpose === 'maskable'));
for (const icon of manifest.icons) assert.deepEqual(dimensions(localFile(icon.src)), icon.sizes.split('x').map(Number));
for (const size of [192, 512]) assert(manifest.icons.some(icon => icon.sizes === `${size}x${size}` && icon.purpose === 'any'));
const robots = localFile('/robots.txt').toString();
assert.match(robots, /User-agent: \*\s+Disallow: \//);
assert.match(robots, /User-agent: WhatsApp/);
assert.match(robots, /Allow: \//);
assert.match(robots, /Disallow: \/api\//);
if (production) {
  const deployment = fs.readFileSync(path.join(root, '.cpanel.yml'), 'utf8');
  for (const file of ['favicon.svg', 'favicon.ico', 'apple-touch-icon.png', 'site.webmanifest', 'robots.txt', 'assets/***']) assert(deployment.includes(`--include=/${file}`), `cPanel excludes ${file}`);
}
console.log(`Branding checks passed (${production ? 'production root and cPanel allow-list' : dist ? 'container build' : 'source'}): static link preview, Apple/Android icons, manifest, and crawler rules.`);
