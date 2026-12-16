import { detectProjectSector, type ThumbnailSector } from './mapHelpers'

function renderSectorArtwork(sector: ThumbnailSector, accent: string, ink: string) {
  switch (sector) {
    case 'jalan':
      return (
        <>
          <path d="M10 56 L26 16 L38 16 L54 56 Z" fill="rgba(255,255,255,0.12)" />
          <path d="M32 18 L32 54" stroke={accent} strokeWidth="2.5" strokeDasharray="5 4" />
          <path d="M12 42 Q32 28 52 42" fill="none" stroke={ink} strokeWidth="2" opacity="0.65" />
        </>
      )
    case 'air':
      return (
        <>
          <path d="M8 38 Q20 30 32 38 T56 38" fill="none" stroke={accent} strokeWidth="2.8" />
          <path d="M8 47 Q20 39 32 47 T56 47" fill="none" stroke={ink} strokeWidth="2" opacity="0.55" />
          <circle cx="32" cy="22" r="7" fill="none" stroke={accent} strokeWidth="2.2" />
        </>
      )
    case 'gedung':
      return (
        <>
          <rect x="14" y="20" width="16" height="32" rx="2" fill="rgba(255,255,255,0.16)" stroke={ink} strokeWidth="1.5" />
          <rect x="34" y="12" width="16" height="40" rx="2" fill="rgba(255,255,255,0.22)" stroke={accent} strokeWidth="1.8" />
          <path d="M19 27 h6 M19 34 h6 M39 20 h6 M39 27 h6 M39 34 h6" stroke={accent} strokeWidth="2" />
        </>
      )
    case 'barang':
      return (
        <>
          <polygon points="32,12 50,22 32,32 14,22" fill={accent} opacity="0.85" />
          <polygon points="14,22 32,32 32,50 14,40" fill="rgba(255,255,255,0.2)" />
          <polygon points="50,22 32,32 32,50 50,40" fill="rgba(255,255,255,0.1)" />
        </>
      )
    case 'konsultansi':
      return (
        <>
          <rect x="14" y="14" width="36" height="36" rx="4" fill="none" stroke={accent} strokeWidth="1.8" strokeDasharray="3 2" />
          <path d="M22 42 L32 20 L42 42 M25 35 L39 35" fill="none" stroke={ink} strokeWidth="2.2" />
        </>
      )
    case 'desa':
      return (
        <>
          <path d="M10 46 Q32 34 54 46 L54 56 L10 56 Z" fill="rgba(255,255,255,0.16)" />
          <path d="M20 38 L32 24 L44 38 Z" fill={accent} opacity="0.9" />
          <rect x="25" y="38" width="14" height="10" fill={ink} opacity="0.8" />
        </>
      )
    default:
      return (
        <>
          <circle cx="24" cy="28" r="8" fill="none" stroke={accent} strokeWidth="2.2" />
          <circle cx="40" cy="36" r="10" fill="rgba(255,255,255,0.16)" stroke={ink} strokeWidth="1.8" />
        </>
      )
  }
}

export function ProjectThumbnail({
  nama,
  jenis,
  metode,
  variant = 'card',
}: {
  nama: string
  jenis?: string
  metode?: string
  variant?: 'card' | 'banner'
}) {
  const theme = detectProjectSector(nama, jenis, metode)

  if (variant === 'banner') {
    return (
      <div
        className="project-thumb-banner"
        style={{ background: `linear-gradient(135deg, ${theme.bgStart} 0%, ${theme.bgEnd} 100%)` }}
        aria-hidden="true"
      >
        <svg viewBox="0 0 64 64" className="project-thumb-banner-svg">
          {renderSectorArtwork(theme.sector, theme.accent, theme.ink)}
        </svg>
        <div className="project-thumb-banner-meta">
          <span style={{ color: theme.accent }}>{theme.label}</span>
          <strong style={{ color: theme.ink }}>{nama}</strong>
        </div>
      </div>
    )
  }

  return (
    <span
      className="project-thumb"
      style={{ background: `linear-gradient(135deg, ${theme.bgStart} 0%, ${theme.bgEnd} 100%)` }}
      title={theme.label}
      aria-hidden="true"
    >
      <svg viewBox="0 0 64 64" width="44" height="44">
        {renderSectorArtwork(theme.sector, theme.accent, theme.ink)}
      </svg>
      <span className="project-thumb-tag" style={{ background: theme.accent, color: '#0F172A' }}>
        {theme.sector}
      </span>
    </span>
  )
}
