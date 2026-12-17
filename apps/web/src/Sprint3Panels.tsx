import { useEffect, useState, type FormEvent } from 'react'
import {
  Bell,
  BellRing,
  Clock,
  Download,
  ExternalLink,
  FileText,
  MessageSquarePlus,
  Scale,
  Send,
  ShieldCheck,
  X,
} from 'lucide-react'
import {
  API_BASE_URL,
  deleteJson,
  fetchJson,
  patchJson,
  postFormData,
  postJson,
  type BatasanDataPayload,
  type LanggananResult,
  type LaporanWargaItem,
  type PaketDetail,
  type PapanKeterbukaanPayload,
  type PerubahanSnapshotItem,
  type PpidCreateResult,
  type PpidDetail,
} from './api'

export function PerubahanPanel({ paketPublicId }: { paketPublicId: string }) {
  const [items, setItems] = useState<PerubahanSnapshotItem[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    fetchJson<PerubahanSnapshotItem[]>(`/api/v1/paket/${paketPublicId}/perubahan`, controller.signal)
      .then((res) => {
        setItems(res.data)
        setError(null)
      })
      .catch((err: unknown) => {
        if (err instanceof DOMException && err.name === 'AbortError') return
        setError(err instanceof Error ? err.message : 'Gagal memuat riwayat perubahan.')
      })
      .finally(() => setLoading(false))
    return () => controller.abort()
  }, [paketPublicId])

  if (loading) return <div className="detail-loading">Memuat timeline perubahan dan arsip snapshot…</div>
  if (error) return <p className="method-note">{error}</p>

  return (
    <div className="detail-section top-flush">
      <h3>Timeline Perubahan & Arsip HTML Sandboxed ({items.length})</h3>
      {items.length === 0 ? (
        <div className="empty-state compact">
          <Clock size={20} />
          <strong>Belum ada perubahan tercatat pasca pengumuman</strong>
          <span>Setiap perubahan nilai pagu, jadwal, atau pemenang yang terdeteksi dari portal resmi akan diarsipkan secara otomatis beserta SHA-256.</span>
        </div>
      ) : (
        <ol className="sprint3-list">
          {items.map((snap) => (
            <li key={snap.snapshot_id} className="sprint3-card">
              <div className="sprint3-card-head">
                <div>
                  <strong>Snapshot #{snap.snapshot_id}</strong>
                  <span className="num-inline">{snap.diambil_pada ? snap.diambil_pada.slice(0, 19).replace('T', ' ') : '—'}</span>
                </div>
                <a
                  className="secondary-button"
                  href={`${API_BASE_URL}${snap.arsip_url}`}
                  target="_blank"
                  rel="noreferrer"
                >
                  Buka arsip sandboxed <ExternalLink size={13} />
                </a>
              </div>
              <div className="sprint3-meta">
                <span>SHA-256: <code className="num-inline">{snap.hash_konten.slice(0, 16)}…</code></span>
                {snap.changed_fields.length > 0 && (
                  <span>Bidang berubah: <strong>{snap.changed_fields.join(', ')}</strong></span>
                )}
              </div>
            </li>
          ))}
        </ol>
      )}
    </div>
  )
}

export function LaporanWargaPanel({ paketPublicId }: { paketPublicId: string }) {
  const [items, setItems] = useState<LaporanWargaItem[]>([])
  const [loading, setLoading] = useState(true)
  const [jenis, setJenis] = useState<'kondisi_lapangan' | 'ketidaksesuaian' | 'pertanyaan'>('kondisi_lapangan')
  const [statusLapangan, setStatusLapangan] = useState<'belum_dikerjakan' | 'berjalan' | 'selesai' | 'rusak_lagi'>('berjalan')
  const [catatan, setCatatan] = useState('')
  const [foto, setFoto] = useState<File | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [feedback, setFeedback] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    fetchJson<LaporanWargaItem[]>(`/api/v1/paket/${paketPublicId}/laporan`, controller.signal)
      .then((res) => setItems(res.data))
      .catch(() => setItems([]))
      .finally(() => setLoading(false))
    return () => controller.abort()
  }, [paketPublicId])

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault()
    if (catatan.trim().length < 10) {
      setFeedback('Catatan lapangan minimal 10 karakter.')
      return
    }
    setSubmitting(true)
    setFeedback(null)
    try {
      const fd = new FormData()
      fd.append('jenis', jenis)
      if (jenis === 'kondisi_lapangan') fd.append('status_lapangan', statusLapangan)
      fd.append('catatan', catatan.trim())
      if (foto) fd.append('foto[]', foto)
      await postFormData<LaporanWargaItem>(`/api/v1/paket/${paketPublicId}/laporan`, fd)
      setCatatan('')
      setFoto(null)
      setFeedback('Laporan warga berhasil dikirim dan diberi label "Laporan warga — belum diverifikasi".')
      const refreshed = await fetchJson<LaporanWargaItem[]>(`/api/v1/paket/${paketPublicId}/laporan`)
      setItems(refreshed.data)
    } catch (err: unknown) {
      setFeedback(err instanceof Error ? err.message : 'Gagal mengirim laporan warga.')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="detail-section top-flush">
      <h3>Laporan Kondisi Lapangan Warga ({items.length})</h3>
      <form className="sprint3-form" onSubmit={(e) => void handleSubmit(e)}>
        <div className="sprint3-form-grid">
          <label>
            Jenis laporan
            <select value={jenis} onChange={(e) => setJenis(e.target.value as 'kondisi_lapangan' | 'ketidaksesuaian' | 'pertanyaan')}>
              <option value="kondisi_lapangan">Kondisi lapangan</option>
              <option value="ketidaksesuaian">Catatan ketidaksesuaian</option>
              <option value="pertanyaan">Pertanyaan publik</option>
            </select>
          </label>
          {jenis === 'kondisi_lapangan' && (
            <label>
              Status fisik di lokasi
              <select value={statusLapangan} onChange={(e) => setStatusLapangan(e.target.value as 'belum_dikerjakan' | 'berjalan' | 'selesai' | 'rusak_lagi')}>
                <option value="belum_dikerjakan">Belum dikerjakan</option>
                <option value="berjalan">Sedang dikerjakan</option>
                <option value="selesai">Selesai dikerjakan</option>
                <option value="rusak_lagi">Perlu perbaikan kembali</option>
              </select>
            </label>
          )}
        </div>
        <label>
          Catatan faktual (maks. 300 karakter, tanpa data pribadi / tuduhan)
          <textarea
            rows={3}
            maxLength={300}
            value={catatan}
            onChange={(e) => setCatatan(e.target.value)}
            placeholder="Contoh: Pengaspalan segmen barat sudah dimulai sejak awal bulan, papan informasi proyek terpasang di lokasi."
            required
          />
        </label>
        <label>
          Foto pendukung opsional (JPEG/PNG/WebP maks. 5 MB — otomatis diberi watermark server & hapus EXIF)
          <input
            type="file"
            accept="image/jpeg,image/png,image/webp"
            onChange={(e) => setFoto(e.target.files?.[0] ?? null)}
          />
        </label>
        <div className="sprint3-form-actions">
          <button type="submit" className="primary-button" disabled={submitting}>
            <MessageSquarePlus size={15} /> {submitting ? 'Mengirim…' : 'Kirim laporan warga'}
          </button>
          {feedback && <span className="sprint3-feedback">{feedback}</span>}
        </div>
      </form>

      {loading ? (
        <div className="detail-loading">Memuat laporan warga…</div>
      ) : items.length === 0 ? (
        <p className="method-note">Belum ada laporan warga untuk paket ini.</p>
      ) : (
        <ul className="sprint3-list">
          {items.map((row) => (
            <li key={row.public_id} className="sprint3-card">
              <div className="sprint3-card-head">
                <strong>{row.jenis.replaceAll('_', ' ')}</strong>
                <span className="provenance warga">● {row.label_verifikasi}</span>
              </div>
              <p className="sprint3-body">{row.catatan}</p>
              <div className="sprint3-meta">
                {row.status_lapangan && <span>Status fisik: {row.status_lapangan.replaceAll('_', ' ')} ·</span>}
                <span>Foto ter-watermark: {row.foto.length} ·</span>
                <span className="num-inline">{row.waktu_server ? row.waktu_server.slice(0, 10) : '—'}</span>
              </div>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}

export function PpidGeneratorPanel({
  detail,
  defaultDoc,
}: {
  detail: PaketDetail
  defaultDoc?: string
}) {
  const [dokumenDiminta, setDokumenDiminta] = useState<string>(
    defaultDoc ?? 'Rincian Anggaran Biaya (RAB / BoQ) dan Salinan Kontrak',
  )
  const [isi, setIsi] = useState<string>(
    `Mohon salinan dokumen resmi terkait paket "${detail.nama}" (Kode Paket ${detail.kode_paket}, TA ${detail.tahun}) sesuai ketentuan UU No. 14 Tahun 2008 tentang Keterbukaan Informasi Publik.`,
  )
  const [created, setCreated] = useState<PpidCreateResult | null>(null)
  const [sentDetail, setSentDetail] = useState<PpidDetail | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const handleCreate = async (e: FormEvent) => {
    e.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      const docs = dokumenDiminta
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean)
      const res = await postJson<PpidCreateResult>('/api/v1/ppid', {
        paket_public_id: detail.public_id,
        dokumen_diminta: docs.length > 0 ? docs : ['Rincian Anggaran Biaya (RAB / BoQ)'],
        isi_permintaan: isi.trim(),
      })
      setCreated(res.data)
      setSentDetail(null)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Gagal membuat draf surat PPID.')
    } finally {
      setSubmitting(false)
    }
  }

  const handleMarkSent = async () => {
    if (!created) return
    setSubmitting(true)
    setError(null)
    try {
      const res = await patchJson<PpidDetail>(`/api/v1/ppid/${created.token}/kirim`, {})
      setSentDetail(res.data)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Gagal mencatat tanggal kirim PPID.')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="detail-section top-flush">
      <h3>Generator Surat Permohonan PPID (UU No. 14/2008 KIP)</h3>
      <p className="method-note">
        Ditujukan kepada PPID <strong>{detail.instansi?.nama ?? 'Instansi Terkait'}</strong>. Tenggat tanggapan resmi adalah 10 hari kerja + 7 hari kerja perpanjangan (Pasal 22 UU KIP).
      </p>

      <form className="sprint3-form" onSubmit={(e) => void handleCreate(e)}>
        <label>
          Dokumen yang dimohonkan (pisahkan dengan koma)
          <input
            type="text"
            value={dokumenDiminta}
            onChange={(e) => setDokumenDiminta(e.target.value)}
            required
          />
        </label>
        <label>
          Uraian permohonan informasi
          <textarea rows={3} value={isi} onChange={(e) => setIsi(e.target.value)} required />
        </label>
        <div className="sprint3-form-actions">
          <button type="submit" className="primary-button" disabled={submitting}>
            <FileText size={15} /> {submitting ? 'Membuat surat…' : 'Buat Draf Surat PPID'}
          </button>
          {error && <span className="sprint3-feedback error">{error}</span>}
        </div>
      </form>

      {created && (
        <div className="sprint3-card highlight">
          <div className="sprint3-card-head">
            <strong>Surat PPID Siap Diunduh</strong>
            <span className="provenance permohonan">◇ {sentDetail?.status ?? created.status}</span>
          </div>
          <div className="sprint3-meta">
            <span>Token lacak (simpan aman): <code className="num-inline">{created.token}</code></span>
            <span>SHA-256 Bukti: <code className="num-inline">{created.hash_bukti.slice(0, 16)}…</code></span>
          </div>
          {sentDetail && (
            <div className="sprint3-deadlines">
              <span>Tanggal kirim: <strong className="num-inline">{sentDetail.tanggal_kirim ?? '—'}</strong></span>
              <span>Tenggat awal (10 hari kerja): <strong className="num-inline">{sentDetail.tenggat_awal ?? '—'}</strong></span>
              <span>Batas perpanjangan (+7 hari kerja): <strong className="num-inline">{sentDetail.tenggat_perpanjangan ?? '—'}</strong></span>
            </div>
          )}
          <div className="sprint3-form-actions">
            <a className="primary-button" href={`${API_BASE_URL}${created.pdf_url}`} target="_blank" rel="noreferrer">
              <Download size={14} /> Unduh Surat PPID (PDF)
            </a>
            <a className="secondary-button" href={`${API_BASE_URL}${created.keberatan_pdf_url}`} target="_blank" rel="noreferrer">
              <Scale size={14} /> Surat Keberatan (PDF)
            </a>
            {!sentDetail && (
              <button type="button" className="secondary-button" onClick={() => void handleMarkSent()} disabled={submitting}>
                <Send size={14} /> Tandai Sudah Dikirim & Hitung Tenggat
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  )
}

export function TransparansiPanel({
  tahun,
  activeKode,
  regionLabel,
  onSelectProvince,
}: {
  tahun: string
  activeKode: string
  regionLabel: string
  onSelectProvince: (kodeBps: string, nama: string) => void
}) {
  const [batasan, setBatasan] = useState<BatasanDataPayload | null>(null)
  const [papan, setPapan] = useState<PapanKeterbukaanPayload | null>(null)
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    const controller = new AbortController()
    Promise.all([
      fetchJson<BatasanDataPayload>(`/api/v1/transparansi/batasan-data?tahun=${encodeURIComponent(tahun)}`, controller.signal),
      fetchJson<PapanKeterbukaanPayload>(`/api/v1/transparansi/papan-keterbukaan?tahun=${encodeURIComponent(tahun)}`, controller.signal),
    ])
      .then(([bRes, pRes]) => {
        setBatasan(bRes.data)
        setPapan(pRes.data)
      })
      .catch(() => {
        setBatasan(null)
        setPapan(null)
      })
      .finally(() => setLoading(false))
    return () => controller.abort()
  }, [tahun])

  if (loading) return <div className="detail-loading">Memuat papan keterbukaan dan batasan data…</div>

  return (
    <section className="mode-section" aria-label="Transparansi, batasan data, dan ekspor">
      <div className="sprint3-card">
        <div className="sprint3-card-head">
          <strong>Unduh Data Terbuka — {regionLabel} (TA {tahun})</strong>
          <span className="provenance resmi"><ShieldCheck size={13} /> Tanpa PII (UU PDP)</span>
        </div>
        <p className="method-note">
          Ekspor daftar proyek publik pada cakupan wilayah aktif dalam format terbuka untuk riset, jurnalisme data, dan pengawasan warga.
        </p>
        <div className="sprint3-form-actions">
          <a className="primary-button" href={`${API_BASE_URL}/api/v1/ekspor/${encodeURIComponent(activeKode)}/${encodeURIComponent(tahun)}.csv`}>
            <Download size={14} /> Unduh CSV
          </a>
          <a className="secondary-button" href={`${API_BASE_URL}/api/v1/ekspor/${encodeURIComponent(activeKode)}/${encodeURIComponent(tahun)}.json`}>
            <Download size={14} /> Unduh JSON
          </a>
        </div>
      </div>

      {batasan && (
        <div className="sprint3-card">
          <h3>Batasan Data & Prinsip Kejujuran (TA {batasan.tahun})</h3>
          <ul className="sprint3-bullets">
            {batasan.prinsip_kejujuran.map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ul>
          <div className="vendor-stats">
            <div><strong className="num">{batasan.ringkasan_kelengkapan.total_paket.toLocaleString('id-ID')}</strong><span>Total paket</span></div>
            <div><strong className="num">{batasan.ringkasan_kelengkapan.paket_tanpa_hps_terbuka.toLocaleString('id-ID')}</strong><span>Tanpa HPS terbuka</span></div>
            <div><strong className="num">{batasan.ringkasan_kelengkapan.paket_tanpa_nilai_kontrak_terbuka.toLocaleString('id-ID')}</strong><span>Tanpa nilai kontrak</span></div>
            <div><strong className="num">{batasan.ringkasan_kelengkapan.dokumen_rab_perlu_ppid.toLocaleString('id-ID')}</strong><span>RAB perlu PPID</span></div>
          </div>
        </div>
      )}

      {papan && papan.provinsi.length > 0 && (
        <div className="sprint3-card">
          <h3>Papan Keterbukaan 38 Provinsi (TA {papan.tahun})</h3>
          <div className="sprint3-table-wrap">
            <table className="sprint3-table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>Provinsi</th>
                  <th>Paket</th>
                  <th>Kelengkapan Dokumen</th>
                  <th>Prioritas</th>
                </tr>
              </thead>
              <tbody>
                {papan.provinsi.map((prov) => (
                  <tr key={prov.kode_bps}>
                    <td className="num-inline">{prov.peringkat}</td>
                    <td>
                      <button
                        type="button"
                        className="crumb-button"
                        onClick={() => onSelectProvince(prov.kode_bps, prov.nama)}
                      >
                        {prov.nama}
                      </button>
                    </td>
                    <td className="num-inline">{prov.total_paket.toLocaleString('id-ID')}</td>
                    <td className="num-inline">
                      {prov.pct_dokumen_lengkap !== null ? `${prov.pct_dokumen_lengkap.toFixed(1)}%` : '—'}
                    </td>
                    <td className="num-inline">{prov.temuan_prioritas}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </section>
  )
}

export function TanggapanResmiPanel({ detail }: { detail: PaketDetail }) {
  const [responses, setResponses] = useState(detail.tanggapan_resmi ?? [])
  const [email, setEmail] = useState('')
  const [verifyToken, setVerifyToken] = useState('')
  const [isi, setIsi] = useState('')
  const [step, setStep] = useState<'request' | 'submit'>('request')
  const [submitting, setSubmitting] = useState(false)
  const [feedback, setFeedback] = useState<string | null>(null)
  const [isError, setIsError] = useState(false)

  const handleRequestVerify = async (e: FormEvent) => {
    e.preventDefault()
    if (!detail.instansi) {
      setIsError(true)
      setFeedback('Paket ini belum terhubung ke instansi pemerintah.')
      return
    }
    setSubmitting(true)
    setFeedback(null)
    setIsError(false)
    try {
      const res = await postJson<{ status: string; domain_terverifikasi: string }, { verify_token?: string }>(
        '/api/v1/tanggapan-resmi/request-verify',
        {
          email: email.trim(),
          instansi_id: detail.instansi.id,
          objek_tipe: 'paket',
          objek_id: detail.public_id,
        },
      )
      if (res.meta.verify_token) {
        setVerifyToken(res.meta.verify_token)
      }
      setStep('submit')
      setFeedback(`Permintaan verifikasi domain ${res.data.domain_terverifikasi} diterima. Masukkan token verifikasi dan isi klarifikasi resmi.`)
    } catch (err: unknown) {
      setIsError(true)
      setFeedback(err instanceof Error ? err.message : 'Verifikasi email .go.id gagal.')
    } finally {
      setSubmitting(false)
    }
  }

  const handleSubmitResponse = async (e: FormEvent) => {
    e.preventDefault()
    setSubmitting(true)
    setFeedback(null)
    setIsError(false)
    try {
      const res = await postJson<{
        id: number
        isi: string
        verifikasi: 'domain' | 'surat'
        tanggal_tanggapan: string
      }>('/api/v1/tanggapan-resmi', {
        verify_token: verifyToken.trim(),
        isi: isi.trim(),
      })
      setResponses((prev) => [
        {
          id: res.data.id,
          instansi_nama: detail.instansi?.nama ?? 'Instansi Resmi',
          isi: res.data.isi,
          verifikasi: res.data.verifikasi,
          tanggal_tanggapan: res.data.tanggal_tanggapan,
          dokumen: null,
        },
        ...prev,
      ])
      setIsi('')
      setVerifyToken('')
      setStep('request')
      setFeedback('Tanggapan resmi OPD berhasil dipublikasikan dengan lencana terverifikasi domain .go.id.')
    } catch (err: unknown) {
      setIsError(true)
      setFeedback(err instanceof Error ? err.message : 'Gagal mengirim tanggapan resmi.')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="detail-section top-flush">
      <h3>Ruang Tanggapan Resmi OPD / PPID ({responses.length})</h3>
      <p className="method-note">
        Instansi pelaksana ({detail.instansi?.nama ?? 'OPD terkait'}) dapat menyampaikan klarifikasi resmi yang diverifikasi melalui domain email <strong>.go.id</strong>.
      </p>

      {responses.length === 0 ? (
        <p className="method-note">Belum ada tanggapan resmi dari instansi untuk paket ini.</p>
      ) : (
        <ul className="sprint3-list">
          {responses.map((item) => (
            <li key={item.id} className="sprint3-card highlight">
              <div className="sprint3-card-head">
                <strong>{item.instansi_nama}</strong>
                <span className="provenance resmi">✓ Terverifikasi ({item.verifikasi})</span>
              </div>
              <p className="sprint3-body">{item.isi}</p>
              <div className="sprint3-meta">
                <span className="num-inline">{item.tanggal_tanggapan.slice(0, 10)}</span>
              </div>
            </li>
          ))}
        </ul>
      )}

      {step === 'request' ? (
        <form className="sprint3-form" onSubmit={(e) => void handleRequestVerify(e)}>
          <label>
            Email resmi instansi (wajib berdomain .go.id)
            <input
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="ppid@instansi.go.id"
              required
            />
          </label>
          <div className="sprint3-form-actions">
            <button type="submit" className="primary-button" disabled={submitting}>
              <ShieldCheck size={15} /> {submitting ? 'Memverifikasi…' : 'Minta Token Verifikasi .go.id'}
            </button>
            {feedback && <span className={`sprint3-feedback ${isError ? 'error' : ''}`}>{feedback}</span>}
          </div>
        </form>
      ) : (
        <form className="sprint3-form" onSubmit={(e) => void handleSubmitResponse(e)}>
          <label>
            Token verifikasi (.go.id)
            <input
              type="text"
              value={verifyToken}
              onChange={(e) => setVerifyToken(e.target.value)}
              required
            />
          </label>
          <label>
            Isi klarifikasi / tanggapan resmi (min. 20 karakter)
            <textarea
              rows={3}
              minLength={20}
              maxLength={3000}
              value={isi}
              onChange={(e) => setIsi(e.target.value)}
              placeholder="Tuliskan klarifikasi resmi terkait progres, dokumen, atau penyesuaian jadwal paket ini."
              required
            />
          </label>
          <div className="sprint3-form-actions">
            <button type="submit" className="primary-button" disabled={submitting}>
              <Send size={14} /> {submitting ? 'Mengirim…' : 'Publikasikan Tanggapan Resmi'}
            </button>
            <button type="button" className="secondary-button" onClick={() => setStep('request')}>
              Kembali
            </button>
            {feedback && <span className={`sprint3-feedback ${isError ? 'error' : ''}`}>{feedback}</span>}
          </div>
        </form>
      )}
    </div>
  )
}

interface StoredWatch {
  unsubscribeToken: string
  frekuensi: 'harian' | 'mingguan'
  channel: string
}

const WATCH_STORAGE_KEY = 'jejakdana_watches_v1'

function readWatchMap(): Record<string, StoredWatch> {
  try {
    const raw = window.localStorage.getItem(WATCH_STORAGE_KEY)
    return raw ? (JSON.parse(raw) as Record<string, StoredWatch>) : {}
  } catch {
    return {}
  }
}

function writeWatchMap(next: Record<string, StoredWatch>) {
  try {
    window.localStorage.setItem(WATCH_STORAGE_KEY, JSON.stringify(next))
  } catch {
    // Abaikan jika penyimpanan browser dibatasi.
  }
}

export function WatchSubscribeControl({
  scopeType,
  targetCode,
  targetLabel,
}: {
  scopeType: 'wilayah' | 'paket'
  targetCode: string
  targetLabel: string
}) {
  const storageKey = `${scopeType}:${targetCode}`
  const [watch, setWatch] = useState<StoredWatch | null>(() => readWatchMap()[storageKey] ?? null)
  const [open, setOpen] = useState(false)
  const [email, setEmail] = useState('')
  const [frekuensi, setFrekuensi] = useState<'harian' | 'mingguan'>('mingguan')
  const [submitting, setSubmitting] = useState(false)
  const [feedback, setFeedback] = useState<string | null>(null)
  const [isError, setIsError] = useState(false)

  async function handleSubscribe(e: FormEvent) {
    e.preventDefault()
    setSubmitting(true)
    setFeedback(null)
    setIsError(false)
    try {
      const cleanEmail = email.trim()
      const payload: Record<string, unknown> = {
        frekuensi,
        channel: cleanEmail ? 'email' : 'browser',
        filter: scopeType === 'wilayah'
          ? { wilayah: targetCode }
          : { paket_public_id: targetCode },
      }
      if (cleanEmail) {
        payload.email = cleanEmail
      }
      const res = await postJson<LanggananResult>('/api/v1/langganan', payload)
      const nextWatch: StoredWatch = {
        unsubscribeToken: res.data.unsubscribe_token,
        frekuensi: res.data.frekuensi,
        channel: res.data.channel,
      }
      const all = readWatchMap()
      all[storageKey] = nextWatch
      writeWatchMap(all)
      setWatch(nextWatch)
      setFeedback(`Pantauan aktif (${res.data.frekuensi}). Token berhenti tersimpan otomatis di browser ini.`)
    } catch (err: unknown) {
      setIsError(true)
      setFeedback(err instanceof Error ? err.message : 'Gagal mengaktifkan pantauan.')
    } finally {
      setSubmitting(false)
    }
  }

  async function handleUnsubscribe() {
    if (!watch) return
    setSubmitting(true)
    setFeedback(null)
    setIsError(false)
    try {
      await deleteJson(`/api/v1/langganan/${encodeURIComponent(watch.unsubscribeToken)}`)
    } catch {
      // Tetap bersihkan state lokal bila token sudah tidak aktif di server.
    } finally {
      const all = readWatchMap()
      delete all[storageKey]
      writeWatchMap(all)
      setWatch(null)
      setSubmitting(false)
      setFeedback('Pantauan dihentikan.')
    }
  }

  return (
    <div className="watch-wrap">
      <button
        type="button"
        className={`secondary-button detail-action-compact watch-trigger ${watch ? 'is-watching' : ''}`}
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        title={watch ? `Sedang memantau ${targetLabel} (${watch.frekuensi})` : `Pantau perubahan pada ${targetLabel}`}
      >
        {watch ? <BellRing size={13} /> : <Bell size={13} />}
        <span>{watch ? `Dipantau (${watch.frekuensi})` : (scopeType === 'wilayah' ? 'Pantau Wilayah' : 'Pantau Proyek')}</span>
      </button>

      {open && (
        <div className="watch-popover" role="region" aria-label={`Pengaturan pantauan ${targetLabel}`}>
          <div className="watch-popover-head">
            <strong>Pantau: {targetLabel}</strong>
            <button type="button" className="icon-close-btn" onClick={() => setOpen(false)} aria-label="Tutup pengaturan pantauan">
              <X size={14} />
            </button>
          </div>
          {watch ? (
            <div className="watch-active-box">
              <span>
                Notifikasi pembaruan jadwal, addendum nilai, atau temuan baru aktif secara <strong>{watch.frekuensi}</strong>.
              </span>
              <div className="sprint3-form-actions">
                <button
                  type="button"
                  className="secondary-button detail-action-compact"
                  disabled={submitting}
                  onClick={() => void handleUnsubscribe()}
                >
                  {submitting ? 'Memproses…' : 'Berhenti Pantau'}
                </button>
                {feedback && <span className={`sprint3-feedback ${isError ? 'error' : ''}`}>{feedback}</span>}
              </div>
            </div>
          ) : (
            <form className="sprint3-form" onSubmit={(e) => void handleSubscribe(e)}>
              <div className="watch-form-row">
                <label>
                  Frekuensi ringkasan
                  <select value={frekuensi} onChange={(e) => setFrekuensi(e.target.value as 'harian' | 'mingguan')}>
                    <option value="mingguan">Mingguan</option>
                    <option value="harian">Harian</option>
                  </select>
                </label>
                <label>
                  Email pengingat (opsional)
                  <input
                    type="email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    placeholder="Kosongkan untuk pantau browser"
                  />
                </label>
              </div>
              <div className="sprint3-form-actions">
                <button type="submit" className="primary-button detail-action-compact" disabled={submitting}>
                  <BellRing size={13} /> {submitting ? 'Menyimpan…' : 'Aktifkan Pantauan'}
                </button>
                {feedback && <span className={`sprint3-feedback ${isError ? 'error' : ''}`}>{feedback}</span>}
              </div>
            </form>
          )}
        </div>
      )}
    </div>
  )
}
