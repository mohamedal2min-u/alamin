import type { NextConfig } from 'next'

// Built as plain static files (out/) so it runs on ordinary web hosting.
// Login redirects, /flocks/<id> shells and image caching live in public/.htaccess.
const nextConfig: NextConfig = {
  output: 'export',
  images: {
    unoptimized: true,
  },
  allowedDevOrigins: ['192.168.0.210'],
}

export default nextConfig
