# Pieces Auto Maroc – Catalogue MCP

A public, **read-only MCP server** (Model Context Protocol) that lets AI assistants such as Claude search a WooCommerce car-parts catalogue: by part, car brand, model, year or OEM reference. It returns live prices, stock and the product URL.

It runs in production on **[pieces-auto-maroc.com](https://pieces-auto-maroc.com/)**, an online store for car body and lighting parts in Morocco (9,000+ parts, 26 brands, prices in MAD).

- **Endpoint:** `https://pieces-auto-maroc.com/mcp`
- **Transport:** Streamable HTTP, JSON-RPC 2.0, JSON responses, stateless
- **Authentication:** none (public catalogue data only)
- **Server card:** [`/.well-known/mcp.json`](https://pieces-auto-maroc.com/.well-known/mcp.json)
- **Announcement (FR):** [Notre catalogue de pièces auto dans votre assistant IA](https://pieces-auto-maroc.com/assistant-ia-mcp-catalogue-pieces-auto/)

## Use it in Claude

1. Open **Settings → Connectors → Add custom connector**.
2. Name: `Pieces Auto Maroc`, URL: `https://pieces-auto-maroc.com/mcp`.
3. Ask: *"How much is a front bumper for a 2010 Dacia Logan on Pieces Auto Maroc?"*

Any MCP client that supports remote Streamable HTTP servers can use the same URL.

## Listings

- **Glama:** [Pieces Auto Maroc on Glama](https://glama.ai/mcp/connectors/io.github.ajermoumustapha/pieces-auto-maroc-mcp). Browse the tools and try the server online before connecting it.
- **Official MCP Registry:** `io.github.ajermoumustapha/pieces-auto-maroc-mcp` ([registry entry](https://registry.modelcontextprotocol.io/v0/servers?search=io.github.ajermoumustapha/pieces-auto-maroc-mcp))

## Tools

| Tool | What it does |
|---|---|
| `search_parts` | Search by part and car (`query`), with optional `brand`, `model`, `year`, `in_stock_only`, `limit` (max 20). Ranks the main part above brackets and grilles. |
| `find_by_reference` | Find parts by OEM or supplier reference. Spaces and dashes are ignored. |
| `list_vehicles` | All brands, or the models and year ranges of one `brand`, with product counts and URLs. |
| `get_part` | One product by `id` or `url`: price, stock, vehicle, reference, description. |
| `shop_info` | Delivery, payment, store, warranty, contact and ordering status. |

All tools are annotated `readOnlyHint: true`. The server never creates orders and never reads customer data.

### Example

```bash
curl -X POST https://pieces-auto-maroc.com/mcp \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"search_parts","arguments":{"query":"pare-choc avant Logan","year":2010,"limit":3}}}'
```

## Run locally (stdio)

Prefer to run the server on your own machine? `server.mjs` is a standalone, dependency-free MCP server (Node.js 18+) with the same 5 tools. It reads the shop's public WooCommerce Store API, so it needs no API key and no account.

```bash
git clone https://github.com/ajermoumustapha/pieces-auto-maroc-mcp
cd pieces-auto-maroc-mcp
node server.mjs
```

Claude Desktop / Cursor configuration:

```json
{
  "mcpServers": {
    "pieces-auto-maroc": {
      "command": "node",
      "args": ["/path/to/pieces-auto-maroc-mcp/server.mjs"]
    }
  }
}
```

Optional environment variable: `PAM_BASE_URL` (default `https://pieces-auto-maroc.com`).


## Install on your own WooCommerce shop

This repository contains a standalone WordPress plugin, `pieces-auto-maroc-mcp.php`.

1. Copy the file to `wp-content/plugins/pieces-auto-maroc-mcp/`.
2. Activate it in **Plugins**. WooCommerce is required.
3. Your server is live at `https://your-site.com/mcp`.

It expects product categories organised as **Brand › Model › Year range** (for example `Dacia › Logan › 2008 - 2012`). Brands default to the top-level product categories.

### Filters

| Filter | Use |
|---|---|
| `pammcp_brand_term_ids` | Array of category IDs that are car brands. |
| `pammcp_shop_info` | Array returned by `shop_info` (delivery, payment, contact…). |
| `pammcp_ordering_note` | One line about how to order, or why ordering is paused. |
| `pammcp_search_query` | Rewrite the search text, for example to correct typos. |
| `pammcp_accessory_words` | Words that push accessories down the results. |
| `pammcp_instructions` | Server instructions sent at `initialize`. |
| `pammcp_rate_limit` | Requests per IP per minute (default 60). |

Example:

```php
add_filter( 'pammcp_shop_info', function ( $info ) {
	$info['delivery'] = '24-48 h in Marrakech, 2-4 days elsewhere in Morocco.';
	$info['payment']  = 'Cash on delivery.';
	return $info;
} );
```

### Performance and safety

- Stateless JSON responses, no long-lived connections.
- Search results cached for 10 minutes, reference lookups for 30, vehicle lists for 6 hours.
- Rate limit of 60 requests per minute per IP (Cloudflare `CF-Connecting-IP` aware).
- Input lengths are capped. All SQL uses `$wpdb->prepare()`.
- Responses send `Cache-Control: no-store` and `X-Robots-Tag: noindex`.

## Protocol support

`initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`, and JSON-RPC batches (up to 10). Protocol versions `2024-11-05`, `2025-03-26`, `2025-06-18` and `2025-11-25`. `GET` returns `405` because the server does not open SSE streams.

## License

MIT © HELPIECES SARL
