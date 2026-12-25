#!/usr/bin/env node
/**
 * Pieces Auto Maroc – standalone MCP server (stdio).
 *
 * A dependency-free Model Context Protocol server that runs on your machine
 * and searches the public catalogue of https://pieces-auto-maroc.com
 * (car body and lighting parts sold in Morocco, prices in MAD) through the
 * shop's public WooCommerce Store API. Read-only: no account, no API key,
 * no personal data.
 *
 * Run:   node server.mjs   (or: npx github:ajermoumustapha/pieces-auto-maroc-mcp)
 * Env:   PAM_BASE_URL (optional, default https://pieces-auto-maroc.com)
 *
 * License: MIT
 */

import { createInterface } from 'node:readline';

const VERSION = '1.1.0';
const BASE = (process.env.PAM_BASE_URL || 'https://pieces-auto-maroc.com').replace(/\/+$/, '');
const STORE = `${BASE}/wp-json/wc/store/v1`;
const TIMEOUT_MS = 15000;
const SUPPORTED_PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

/* Top-level categories that are part types, not car brands. */
const NON_BRAND_SLUGS = new Set([
  'non-classe', 'uncategorized', 'carrosserie-arriere', 'carrosserie-avant-maroc',
  'eclairage-voiture', 'fiat-2014-2018', 'pare-chocs-et-accessoires', 'mirroir-et-retroviseur-voitures',
]);

/* ---------------------------------------------------------------- helpers */

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', laquo: '«', raquo: '»', rsquo: '’', lsquo: '‘', ndash: '–', mdash: '—', hellip: '…' };

function decode(str) {
  return String(str ?? '')
    .replace(/&#(\d+);/g, (_, n) => String.fromCodePoint(Number(n)))
    .replace(/&#x([0-9a-f]+);/gi, (_, h) => String.fromCodePoint(parseInt(h, 16)))
    .replace(/&([a-z]+);/gi, (m, e) => ENTITIES[e.toLowerCase()] ?? m);
}

function stripTags(html) {
  return decode(String(html ?? '').replace(/<[^>]*>/g, ' ')).replace(/\s+/g, ' ').trim();
}

function cleanName(name) {
  return decode(name).replace(/\s+Maroc\b/gi, '').replace(/\s+/g, ' ').trim();
}

function normRef(ref) {
  return String(ref ?? '').toUpperCase().replace(/[^A-Z0-9]/g, '');
}

/* Best-effort OEM reference from a product title ("… OEM : 620226857R", "… => 620226857R", "… = 98252028XY"). */
function extractOem(name) {
  const n = decode(name);
  const m = n.match(/\bOEM\s*:?\s*([A-Z0-9][A-Z0-9 .\-]{4,})/i);
  if (m) return m[1].trim().split(/\s+=|\s{2,}/)[0].trim();
  const arrows = [...n.matchAll(/(?:=>|=|Réf\s*:)\s*([A-Z0-9][A-Z0-9\-]{4,})/gi)].map((x) => x[1]);
  const withDigit = arrows.filter((a) => /\d/.test(a));
  return withDigit.length ? withDigit[withDigit.length - 1] : null;
}

function price(p) {
  const pr = p?.prices;
  if (!pr || pr.price === undefined || pr.price === '') return null;
  const unit = Number.isInteger(pr.currency_minor_unit) ? pr.currency_minor_unit : 2;
  return Math.round((Number(pr.price) / 10 ** unit) * 100) / 100;
}

async function getJson(url) {
  const ctrl = new AbortController();
  const t = setTimeout(() => ctrl.abort(), TIMEOUT_MS);
  try {
    const res = await fetch(url, {
      signal: ctrl.signal,
      headers: { Accept: 'application/json', 'User-Agent': `pieces-auto-maroc-mcp/${VERSION} (+https://github.com/ajermoumustapha/pieces-auto-maroc-mcp)` },
    });
    if (!res.ok) throw new Error(`Catalogue request failed (HTTP ${res.status}).`);
    return { data: await res.json(), headers: res.headers };
  } catch (e) {
    if (e.name === 'AbortError') throw new Error('Catalogue request timed out.');
    throw e;
  } finally {
    clearTimeout(t);
  }
}

/* ------------------------------------------------------------- categories */

let categoryCache = null;
let categoryCacheAt = 0;

async function categories() {
  if (categoryCache && Date.now() - categoryCacheAt < 6 * 3600 * 1000) return categoryCache;
  const all = [];
  for (let page = 1; page <= 10; page++) {
    const { data, headers } = await getJson(`${STORE}/products/categories?per_page=100&page=${page}`);
    if (!Array.isArray(data) || data.length === 0) break;
    all.push(...data);
    const pages = Number(headers.get('x-wp-totalpages') || 1);
    if (page >= pages) break;
  }
  const byId = new Map(all.map((c) => [c.id, { ...c, name: decode(c.name) }]));
  categoryCache = { list: [...byId.values()], byId };
  categoryCacheAt = Date.now();
  return categoryCache;
}

function isBrand(c) {
  return c.parent === 0 && !NON_BRAND_SLUGS.has(c.slug) && c.count > 0;
}

/* "Dacia Logan 2008-2012" from the product's categories, using the category tree. */
function vehicleLabel(productCats, cats) {
  if (!cats) return null;
  let best = null;
  for (const pc of productCats || []) {
    const chain = [];
    let cur = cats.byId.get(pc.id);
    let guard = 0;
    while (cur && guard++ < 6) { chain.unshift(cur); cur = cur.parent ? cats.byId.get(cur.parent) : null; }
    if (chain.length && isBrand(chain[0]) && (!best || chain.length > best.length)) best = chain;
  }
  if (!best) return null;
  return best.map((c) => c.name.replace(/\s*-\s*/g, '-')).join(' ').replace(/\s+/g, ' ').trim();
}

function shapeProduct(p, cats) {
  const img = Array.isArray(p.images) && p.images[0] ? p.images[0].src : null;
  return {
    id: p.id,
    name: cleanName(p.name),
    price_mad: price(p),
    in_stock: Boolean(p.is_in_stock),
    vehicle: vehicleLabel(p.categories, cats),
    oem_reference: extractOem(p.name),
    sku: p.sku || null,
    url: p.permalink || null,
    image: img,
  };
}

async function tryCategories() {
  try { return await categories(); } catch { return null; }
}

/* ------------------------------------------------------------------ tools */

const TOOLS = [
  {
    name: 'search_parts',
    title: 'Search car parts',
    description: 'Search the Pieces Auto Maroc catalogue of car body and lighting parts (bumpers, headlights, tail lights, mirrors, grilles, wings, bonnets…) by part name and/or car brand, model and year. Returns name, price in MAD, stock, vehicle, OEM reference and product URL.',
    inputSchema: {
      type: 'object',
      properties: {
        query: { type: 'string', description: 'Part and/or vehicle, e.g. "pare choc avant Dacia Logan 2010" or "rétroviseur Peugeot 208".' },
        limit: { type: 'integer', minimum: 1, maximum: 20, default: 10, description: 'Maximum number of results.' },
        in_stock_only: { type: 'boolean', default: true, description: 'Only return parts that are in stock.' },
      },
      required: ['query'],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, openWorldHint: true, idempotentHint: true },
  },
  {
    name: 'find_by_reference',
    title: 'Find a part by OEM reference',
    description: 'Find catalogue parts that match a manufacturer (OEM) reference or item reference, e.g. "620226857R". Spaces and dashes are ignored.',
    inputSchema: {
      type: 'object',
      properties: { reference: { type: 'string', description: 'OEM or item reference.' } },
      required: ['reference'],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, openWorldHint: true, idempotentHint: true },
  },
  {
    name: 'get_part',
    title: 'Get part details',
    description: 'Get the details of one catalogue part by its product ID (as returned by search_parts).',
    inputSchema: {
      type: 'object',
      properties: { id: { type: 'integer', minimum: 1, description: 'Product ID.' } },
      required: ['id'],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, openWorldHint: true, idempotentHint: true },
  },
  {
    name: 'list_vehicles',
    title: 'List brands and models',
    description: 'List the car brands covered by the catalogue, or, when a brand is given, its models and year ranges with part counts and category URLs.',
    inputSchema: {
      type: 'object',
      properties: { brand: { type: 'string', description: 'Optional brand, e.g. "Dacia", "Peugeot", "Hyundai".' } },
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true, openWorldHint: true, idempotentHint: true },
  },
  {
    name: 'shop_info',
    title: 'Shop information',
    description: 'General information about Pieces Auto Maroc: what it sells, delivery, payment, store location, returns and contact.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
    annotations: { readOnlyHint: true, openWorldHint: false, idempotentHint: true },
  },
];

async function searchProducts(query, perPage, inStockOnly) {
  const params = new URLSearchParams({ search: query, per_page: String(perPage) });
  if (inStockOnly) params.set('stock_status', 'instock');
  const { data } = await getJson(`${STORE}/products?${params}`);
  return Array.isArray(data) ? data : [];
}

const HANDLERS = {
  async search_parts({ query, limit = 10, in_stock_only = true }) {
    const q = String(query ?? '').trim();
    if (!q) throw new Error('query is required.');
    const n = Math.min(Math.max(parseInt(limit, 10) || 10, 1), 20);
    const [items, cats] = await Promise.all([searchProducts(q, n, in_stock_only !== false), tryCategories()]);
    return { query: q, count: items.length, results: items.map((p) => shapeProduct(p, cats)) };
  },

  async find_by_reference({ reference }) {
    const raw = String(reference ?? '').trim();
    const ref = normRef(raw);
    if (ref.length < 4) throw new Error('reference must have at least 4 letters or digits.');
    const [a, b, cats] = await Promise.all([
      searchProducts(raw, 20, false),
      raw.replace(/[\s.\-]/g, '') !== raw ? searchProducts(raw.replace(/[\s.\-]/g, ''), 20, false) : Promise.resolve([]),
      tryCategories(),
    ]);
    const seen = new Set();
    const matches = [];
    for (const p of [...a, ...b]) {
      if (seen.has(p.id)) continue;
      seen.add(p.id);
      if (normRef(p.name).includes(ref) || normRef(p.sku).includes(ref)) matches.push(shapeProduct(p, cats));
    }
    return { reference: raw, count: matches.length, results: matches };
  },

  async get_part({ id }) {
    const pid = parseInt(id, 10);
    if (!pid || pid < 1) throw new Error('id must be a positive integer.');
    const [{ data: p }, cats] = await Promise.all([getJson(`${STORE}/products/${pid}`), tryCategories()]);
    return {
      ...shapeProduct(p, cats),
      description: stripTags(p.short_description || p.description).slice(0, 1200) || null,
      categories: (p.categories || []).map((c) => decode(c.name)),
    };
  },

  async list_vehicles({ brand } = {}) {
    const cats = await categories();
    const brands = cats.list.filter(isBrand).sort((x, y) => x.name.localeCompare(y.name));
    if (!brand) {
      return { count: brands.length, brands: brands.map((b) => ({ brand: b.name, products: b.count, url: b.permalink })) };
    }
    const wanted = String(brand).toLowerCase().replace(/[^a-z0-9]/g, '');
    const b = brands.find((x) => x.name.toLowerCase().replace(/[^a-z0-9]/g, '') === wanted)
      || brands.find((x) => x.slug.replace(/[^a-z0-9]/g, '').includes(wanted));
    if (!b) return { brand, found: false, available_brands: brands.map((x) => x.name) };
    const children = (pid) => cats.list.filter((c) => c.parent === pid && c.count > 0).sort((x, y) => x.name.localeCompare(y.name));
    return {
      brand: b.name,
      url: b.permalink,
      models: children(b.id).map((m) => ({
        model: m.name,
        products: m.count,
        url: m.permalink,
        year_ranges: children(m.id).map((y) => ({ years: y.name.replace(/\s*-\s*/g, '-'), products: y.count, url: y.permalink })),
      })),
    };
  },

  async shop_info() {
    return {
      name: 'Pieces Auto Maroc (HELPIECES SARL)',
      website: `${BASE}/`,
      sells: 'Car body and lighting parts (bumpers, headlights, tail lights, mirrors, grilles, wings, bonnets…) for Dacia, Renault, Peugeot, Hyundai, Kia, Ford, Volkswagen, Toyota, BMW, Mercedes and more.',
      quality: 'Original manufacturer parts or compatible parts of equivalent quality, with warranty.',
      delivery: '24–48 h in Marrakech, 2–4 days elsewhere in Morocco.',
      payment: 'Cash on delivery.',
      store: 'Guéliz, Marrakech (pick-up possible).',
      returns: 'Exchange within 7 days under the terms of sale.',
      compatibility_check: 'Send the reference, a photo or the registration card: compatibility is checked before shipping.',
      phone_whatsapp: '+212 7 54 09 48 34',
      warranty_url: `${BASE}/pieces-auto-maroc-garantie/`,
      hosted_mcp_endpoint: `${BASE}/mcp`,
    };
  },
};

/* --------------------------------------------------------------- protocol */

function send(msg) {
  process.stdout.write(`${JSON.stringify(msg)}\n`);
}

function reply(id, result) { send({ jsonrpc: '2.0', id, result }); }
function fail(id, code, message) { send({ jsonrpc: '2.0', id, error: { code, message } }); }

async function handle(msg) {
  const { id, method, params } = msg;
  const isRequest = id !== undefined && id !== null;

  switch (method) {
    case 'initialize': {
      const asked = params?.protocolVersion;
      const protocolVersion = SUPPORTED_PROTOCOLS.includes(asked) ? asked : SUPPORTED_PROTOCOLS[0];
      return reply(id, {
        protocolVersion,
        capabilities: { tools: { listChanged: false } },
        serverInfo: { name: 'pieces-auto-maroc-mcp', title: 'Pieces Auto Maroc', version: VERSION },
        instructions: 'Read-only catalogue of car body and lighting parts sold in Morocco (prices in MAD). search_parts searches by part and car; find_by_reference searches by OEM reference; get_part returns one part; list_vehicles lists brands and models; shop_info describes the shop.',
      });
    }
    case 'ping':
      return isRequest ? reply(id, {}) : undefined;
    case 'tools/list':
      return reply(id, { tools: TOOLS });
    case 'tools/call': {
      const name = params?.name;
      const handler = Object.hasOwn(HANDLERS, name) ? HANDLERS[name] : null;
      if (!handler) return fail(id, -32602, `Unknown tool: ${name}`);
      try {
        const result = await handler(params?.arguments || {});
        return reply(id, { content: [{ type: 'text', text: JSON.stringify(result) }], structuredContent: result, isError: false });
      } catch (e) {
        return reply(id, { content: [{ type: 'text', text: `Error: ${e.message}` }], isError: true });
      }
    }
    case 'resources/list':
      return reply(id, { resources: [] });
    case 'prompts/list':
      return reply(id, { prompts: [] });
    default:
      if (!isRequest || String(method).startsWith('notifications/')) return undefined;
      return fail(id, -32601, `Method not found: ${method}`);
  }
}

const rl = createInterface({ input: process.stdin, terminal: false });
rl.on('line', (line) => {
  const text = line.trim();
  if (!text) return;
  let msg;
  try { msg = JSON.parse(text); } catch { return fail(null, -32700, 'Parse error'); }
  const batch = Array.isArray(msg) ? msg : [msg];
  for (const m of batch) {
    if (!m || typeof m !== 'object' || m.jsonrpc !== '2.0') { fail(m?.id ?? null, -32600, 'Invalid Request'); continue; }
    Promise.resolve(handle(m)).catch((e) => { if (m.id !== undefined) fail(m.id, -32603, e.message); });
  }
});
rl.on('close', () => process.exit(0));
process.on('SIGTERM', () => process.exit(0));
