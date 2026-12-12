import DetailClient from './DetailClient'

// Static export: one HTML shell (/notifications/_) serves every id; the web server
// rewrites /notifications/<id> to it and the client reads the id from the URL.
export function generateStaticParams() {
  return [{ id: '_' }]
}

export default function Page() {
  return <DetailClient />
}
