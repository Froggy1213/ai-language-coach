/**
 * Plain-HTTP/WS loopback origins used by `docker compose --profile full`, which
 * serves the production Nitro build over HTTP on localhost/127.0.0.1.
 *
 * Opt-in only via `NUXT_ALLOW_LOCAL_CSP=true` (checked at build time in
 * `nuxt.config.ts` and at runtime in `server/plugins/csp.ts`) so AWS/TLS
 * production deployments never emit loopback origins in `connect-src`.
 */
export const LOCAL_FULL_PROFILE_CONNECT_SRC = [
  'http://localhost:8000',
  'http://127.0.0.1:8000',
  'ws://localhost:8081',
  'ws://127.0.0.1:8081',
  'ws://localhost:7880',
  'ws://127.0.0.1:7880',
  'http://localhost:7880',
  'http://127.0.0.1:7880',
  'http://localhost:9000',
  'http://127.0.0.1:9000',
] as const

/**
 * Appends deduplicated source tokens to a single directive within a CSP header
 * string, preserving existing tokens and directive order.
 */
export function appendCspDirectiveTokens(
  csp: string,
  directive: string,
  tokensToAdd: readonly string[],
): string {
  if (tokensToAdd.length === 0) {
    return csp
  }

  const escapedDirective = directive.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  const directiveRe = new RegExp(`(^|;\\s*)${escapedDirective}\\s+([^;]+)`, 'i')

  return csp.replace(directiveRe, (_full, prefix: string, value: string) => {
    const tokens = value.trim().split(/\s+/)
    const seen = new Set(tokens)

    for (const token of tokensToAdd) {
      if (!seen.has(token)) {
        tokens.push(token)
        seen.add(token)
      }
    }

    return `${prefix}${directive} ${tokens.join(' ')}`
  })
}
