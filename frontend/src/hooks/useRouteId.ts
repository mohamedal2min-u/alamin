'use client'

import { usePathname } from 'next/navigation'

/** Last path segment, e.g. "42" for /flocks/42 (works with the static-export shell). */
export function useRouteId(): string {
  const pathname = usePathname() ?? ''
  const parts = pathname.replace(/\/+$/, '').split('/')
  return decodeURIComponent(parts[parts.length - 1] ?? '')
}
