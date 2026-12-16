import {
  Briefcase,
  Building2,
  Compass,
  Droplets,
  HardHat,
  Home,
  Package as PackageIcon,
  Route,
} from 'lucide-react'
import { detectProjectSector, type ThumbnailSector } from './mapHelpers'

const CONSTRUCTION_WORK_RE =
  /\b(pembangunan|rehabilitasi|rekonstruksi|normalisasi|bendungan|bendung|tanggul|drainase|spam|irigasi|konstruksi|renovasi|peningkatan)\b/i

const SECTOR_ICON_STYLES: Record<ThumbnailSector | 'konstruksi_sda', { bg: string; border: string; fg: string }> = {
  jalan: { bg: '#FFFBEB', border: '#FDE68A', fg: '#B45309' },
  air: { bg: '#F0F9FF', border: '#BAE6FD', fg: '#0369A1' },
  konstruksi_sda: { bg: '#FFF7ED', border: '#FED7AA', fg: '#C2410C' },
  gedung: { bg: '#F8FAFC', border: '#E2E8F0', fg: '#334155' },
  barang: { bg: '#F5F3FF', border: '#DDD6FE', fg: '#6D28D9' },
  konsultansi: { bg: '#EEF2FF', border: '#C7D2FE', fg: '#4338CA' },
  desa: { bg: '#ECFDF5', border: '#A7F3D0', fg: '#047857' },
  layanan: { bg: '#F8FAFC', border: '#E2E8F0', fg: '#475569' },
}

function isWaterConstructionWork(sector: ThumbnailSector, nama: string, jenis?: string): boolean {
  if (sector !== 'air') return false
  return jenis === 'konstruksi' || CONSTRUCTION_WORK_RE.test(nama)
}

function renderSectorIcon(sector: ThumbnailSector | 'konstruksi_sda', size: number) {
  switch (sector) {
    case 'jalan':
      return <Route size={size} strokeWidth={1.85} />
    case 'konstruksi_sda':
      return <HardHat size={size} strokeWidth={1.85} />
    case 'air':
      return <Droplets size={size} strokeWidth={1.85} />
    case 'gedung':
      return <Building2 size={size} strokeWidth={1.85} />
    case 'barang':
      return <PackageIcon size={size} strokeWidth={1.85} />
    case 'konsultansi':
      return <Compass size={size} strokeWidth={1.85} />
    case 'desa':
      return <Home size={size} strokeWidth={1.85} />
    default:
      return <Briefcase size={size} strokeWidth={1.85} />
  }
}

export function ProjectThumbnail({
  nama,
  jenis,
  metode,
}: {
  nama: string
  jenis?: string
  metode?: string
}) {
  const theme = detectProjectSector(nama, jenis, metode)
  const iconKey = isWaterConstructionWork(theme.sector, nama, jenis) ? 'konstruksi_sda' : theme.sector
  const palette = SECTOR_ICON_STYLES[iconKey]
  const titleLabel = iconKey === 'konstruksi_sda' ? 'Konstruksi Infrastruktur Air & SDA' : theme.label

  return (
    <span
      className="project-thumb"
      style={{ background: palette.bg, borderColor: palette.border, color: palette.fg }}
      title={titleLabel}
      aria-hidden="true"
    >
      {renderSectorIcon(iconKey, 18)}
    </span>
  )
}
