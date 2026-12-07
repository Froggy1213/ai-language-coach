import { createHash } from 'node:crypto'
import { getResponseHeader, setResponseHeader } from 'h3'

const SCRIPT_TAG_RE = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi
const SRC_ATTR_RE = /\bsrc\s*=/i
const TYPE_ATTR_RE = /\btype\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i

// Script types that browsers execute under `script-src` (including importmap).
// Non-executable data blocks such as `application/json` (`__NUXT_DATA__`) are
// ignored so they don't bloat the CSP header.
const EXECUTABLE_SCRIPT_TYPES = new Set([
  '',
  'text/javascript',
  'application/javascript',
  'module',
  'importmap',
])

function inlineScriptHashes(html: string): string[] {
  const hashes = new Set<string>()
  SCRIPT_TAG_RE.lastIndex = 0

  for (const match of html.matchAll(SCRIPT_TAG_RE)) {
    const attrs = match[1] ?? ''
    const body = match[2] ?? ''
    if (!body || SRC_ATTR_RE.test(attrs)) {
      continue
    }

    const typeMatch = attrs.match(TYPE_ATTR_RE)
    const rawType = (typeMatch?.[1] ?? typeMatch?.[2] ?? typeMatch?.[3] ?? '').trim().toLowerCase()
    if (!EXECUTABLE_SCRIPT_TYPES.has(rawType)) {
      continue
    }

    const digest = createHash('sha256').update(body, 'utf8').digest('base64')
    hashes.add(`'sha256-${digest}'`)
  }

  return [...hashes]
}

/**
 * Nuxt 4 SPA mode (`ssr: false`) emits two dynamic inline `<script>` tags on
 * every HTML shell in addition to the static theme bootstrap script:
 *  - `<script type="importmap">` (content changes per build hash)
 *  - `<script>window.__NUXT__={};window.__NUXT__.config=...</script>` (varies by runtime env)
 *
 * Hashing the rendered inline scripts per HTML response keeps `script-src`
 * strictly hash-pinned (no `'unsafe-inline'`) without breaking SPA hydration.
 */
export default defineNitroPlugin((nitroApp) => {
  nitroApp.hooks.hook('render:response', (response, { event }) => {
    if (typeof response.body !== 'string') {
      return
    }

    // routeRules headers are already attached to `event` by Nitro's routeRules
    // middleware before `render:response` runs.
    const existing = getResponseHeader(event, 'content-security-policy')
    if (typeof existing !== 'string') {
      return
    }

    const hashes = inlineScriptHashes(response.body)
    if (hashes.length === 0) {
      return
    }

    const updated = existing.replace(/(^|;\s*)script-src\s+([^;]+)/i, (_full, prefix: string, value: string) => {
      const tokens = value.trim().split(/\s+/)
      const seen = new Set(tokens)
      for (const hash of hashes) {
        if (!seen.has(hash)) {
          tokens.push(hash)
          seen.add(hash)
        }
      }
      return `${prefix}script-src ${tokens.join(' ')}`
    })

    setResponseHeader(event, 'Content-Security-Policy', updated)
  })
})
