import { readFileSync } from 'node:fs'
import { BlockList, isIP } from 'node:net'
import type { Server } from 'node:http'
import type { Plugin } from 'vite'

/**
 * Client IP allow-list for the Vite dev / preview server: the same rule as the compose stack's
 * nginx (configuration/nginx/entrypoint.d/05-ip-allowlist.sh).
 *
 *   ALLOWED_IPS   extra addresses / CIDRs, comma or space separated. Empty = this machine only.
 *
 * Always allowed: loopback, and the container's default gateway, the address a browser on the
 * host arrives from through Docker's published port (docker-proxy). Remote clients keep their own
 * address, so the list still decides for them.
 *
 * Filtering happens on the TCP connection, before HTTP: page loads, module requests and the HMR
 * websocket are all covered, and a refused client learns nothing about the app. An invalid
 * entry stops the server from starting (fails closed).
 */
export function ipAllowlist(raw: string | undefined = process.env.ALLOWED_IPS): Plugin {
  const allowed = buildList(raw)

  const guard = (server: Server | null | undefined) => {
    server?.on('connection', (socket) => {
      const address = normalise(socket.remoteAddress)
      if (!address || !allowed.check(address, isIP(address) === 6 ? 'ipv6' : 'ipv4')) {
        console.warn(`[ip-allowlist] refused ${socket.remoteAddress ?? 'unknown'}`)
        socket.destroy()
      }
    })
  }

  return {
    name: 'ip-allowlist',
    configureServer: (server) => guard(server.httpServer as Server | null),
    configurePreviewServer: (server) => guard(server.httpServer as Server | null)
  }
}

function buildList(raw: string | undefined): BlockList {
  const list = new BlockList()
  list.addAddress('127.0.0.1', 'ipv4')
  list.addAddress('::1', 'ipv6')
  const gateway = dockerGateway()
  if (gateway) list.addAddress(gateway, 'ipv4')

  for (const entry of (raw ?? '').split(/[\s,]+/).filter(Boolean)) {
    const [address, prefix] = entry.split('/')
    const family = isIP(address)
    const bits = prefix === undefined ? null : Number(prefix)
    const maxBits = family === 6 ? 128 : 32
    if (!family || (bits !== null && (!/^\d+$/.test(prefix) || bits > maxBits))) {
      throw new Error(`ALLOWED_IPS: '${entry}' is not an IP address or CIDR`)
    }
    const type = family === 6 ? 'ipv6' : 'ipv4'
    if (bits === null) list.addAddress(address, type)
    else list.addSubnet(address, bits, type)
  }
  return list
}

/** An IPv4 client on a dual-stack socket shows up as ::ffff:a.b.c.d */
function normalise(address: string | undefined): string | null {
  if (!address) return null
  return address.startsWith('::ffff:') && isIP(address.slice(7)) === 4 ? address.slice(7) : address
}

/** Default route's gateway from /proc/net/route (Linux containers); null elsewhere */
function dockerGateway(): string | null {
  try {
    const row = readFileSync('/proc/net/route', 'utf8')
      .split('\n')
      .slice(1)
      .map((line) => line.trim().split(/\s+/))
      .find((cols) => cols[1] === '00000000' && cols[2] && cols[2] !== '00000000')
    if (!row) return null
    // Little-endian hex: 010013AC = 172.19.0.1
    const hex = row[2]
    return [6, 4, 2, 0].map((i) => parseInt(hex.slice(i, i + 2), 16)).join('.')
  } catch {
    return null
  }
}
