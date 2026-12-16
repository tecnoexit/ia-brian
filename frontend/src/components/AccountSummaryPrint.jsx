import { Printer, X } from 'lucide-react'
import { formatDate, formatMoney } from '../lib/format'
import { voidStatusLabel } from '../lib/roles'

const DARK = '#2c3e50'
const BRAND = {
  name: 'DistribuidoraD2',
  address: 'Av. Gral. Juan Facundo Quiroga 1143',
}

function HeaderCell({ children, width, align = 'left' }) {
  return (
    <td
      style={{
        width,
        textAlign: align,
        padding: '4px 8px',
        fontWeight: 'bold',
        fontSize: '12px',
        backgroundColor: DARK,
        color: '#fff',
      }}
    >
      {children}
    </td>
  )
}

// Vista previa de impresión del resumen de cuenta corriente de un vendedor:
// logo + encabezado (marca, vendedor, período filtrado, fecha de emisión) +
// tabla de boletas (N° · Fecha · Cliente · Total · Estado) + fila TOTAL.
// Las anuladas figuran en la tabla pero no se suman (igual que el CSV).
export default function AccountSummaryPrint({
  sellerName = '',
  rows = [],
  totalCount = 0,
  dateFrom = '',
  dateTo = '',
  search = '',
  onClose,
}) {
  const total = rows.reduce(
    (sum, inv) => (inv.void_status === 'anulada' ? sum : sum + (Number(inv.total) || 0)),
    0,
  )
  const iso = (v) => (v ? v.split('-').reverse().join('/') : '')
  const period = dateFrom || dateTo ? `${iso(dateFrom) || '—'} al ${iso(dateTo) || '—'}` : 'Todo el período'
  const emitted = new Date().toLocaleDateString('es-AR')

  return (
    <div className="fixed inset-0 z-50 flex flex-col bg-slate-200">
      <div className="print:hidden flex flex-wrap items-center justify-between gap-3 border-b bg-white px-6 py-3 shadow-sm">
        <span className="text-sm text-slate-500">
          Vista previa de impresión — Cuenta corriente · {sellerName}
        </span>
        <div className="flex items-center gap-4">
          <button
            onClick={onClose}
            className="flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50"
          >
            <X size={16} /> Cerrar
          </button>
          <button
            onClick={() => window.print()}
            className="flex items-center gap-1.5 rounded-lg bg-green-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-700"
          >
            <Printer size={16} /> Imprimir
          </button>
        </div>
      </div>

      <div className="flex-1 overflow-auto py-6">
        <div
          id="print-area"
          className="mx-auto w-[210mm] min-h-[297mm] bg-white p-8 shadow-lg"
          style={{ fontFamily: 'Arial, sans-serif', fontSize: '12pt', color: '#333' }}
        >
          {/* Encabezado */}
          <table style={{ width: '100%', borderCollapse: 'collapse', marginBottom: '16px' }}>
            <tbody>
              <tr>
                <td style={{ width: '25%', verticalAlign: 'top' }}>
                  <img
                    src="/assets/logo-ferreteria-d2.png"
                    alt=""
                    style={{ width: '70px', height: '70px', objectFit: 'contain' }}
                  />
                </td>
                <td style={{ width: '50%', textAlign: 'center', verticalAlign: 'top', fontSize: '12px', color: '#34495e' }}>
                  <div style={{ fontSize: '16px', fontWeight: 'bold', color: '#34495e', marginBottom: '4px' }}>
                    {BRAND.name}
                  </div>
                  {BRAND.address}
                </td>
                <td style={{ width: '25%', textAlign: 'right', verticalAlign: 'top', fontSize: '14px', fontWeight: 'bold' }}>
                  CUENTA CORRIENTE
                  <div style={{ fontSize: '11px', fontWeight: 'normal', color: '#34495e', marginTop: '4px' }}>
                    Resumen de boletas
                  </div>
                </td>
              </tr>
            </tbody>
          </table>

          {/* Vendedor / período / fecha de emisión */}
          <table style={{ width: '100%', borderCollapse: 'collapse', marginBottom: '16px' }}>
            <tbody>
              <tr>
                <HeaderCell width="35%">VENDEDOR</HeaderCell>
                <HeaderCell width="35%">PERÍODO</HeaderCell>
                <HeaderCell width="30%">FECHA DE EMISIÓN</HeaderCell>
              </tr>
              <tr>
                <td style={{ padding: '8px', fontSize: '11pt' }}>{sellerName || '—'}</td>
                <td style={{ padding: '8px', fontSize: '11pt' }}>
                  {period}
                  {search && (
                    <div style={{ fontSize: '9pt', color: '#666', fontStyle: 'italic', marginTop: '2px' }}>
                      Búsqueda por N° de boleta: {search}
                    </div>
                  )}
                </td>
                <td style={{ padding: '8px', fontSize: '11pt' }}>{emitted}</td>
              </tr>
            </tbody>
          </table>

          {/* Boletas */}
          <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '10pt' }}>
            <thead>
              <tr>
                <HeaderCell width="10%" align="center">N°</HeaderCell>
                <HeaderCell width="22%">FECHA</HeaderCell>
                <HeaderCell width="36%">CLIENTE</HeaderCell>
                <HeaderCell width="17%" align="right">TOTAL</HeaderCell>
                <HeaderCell width="15%" align="center">ESTADO</HeaderCell>
              </tr>
            </thead>
            <tbody>
              {rows.map((inv, idx) => {
                const bg = idx % 2 === 0 ? '#fff' : '#ecf0f1'
                const voided = inv.void_status === 'anulada'
                return (
                  <tr key={inv.id}>
                    <td style={{ textAlign: 'center', padding: '4px 8px', backgroundColor: bg }}>#{inv.id}</td>
                    <td style={{ padding: '4px 8px', backgroundColor: bg }}>{formatDate(inv.created_at)}</td>
                    <td style={{ padding: '4px 8px', backgroundColor: bg }}>{inv.client_name}</td>
                    <td
                      style={{
                        textAlign: 'right',
                        padding: '4px 8px',
                        backgroundColor: bg,
                        ...(voided ? { textDecoration: 'line-through', color: '#999' } : {}),
                      }}
                    >
                      {formatMoney(inv.total)}
                    </td>
                    <td style={{ textAlign: 'center', padding: '4px 8px', backgroundColor: bg }}>
                      {voidStatusLabel(inv.void_status)}
                    </td>
                  </tr>
                )
              })}
              <tr>
                <td colSpan={5} style={{ textAlign: 'right', padding: '6px 8px', fontWeight: 'bold' }}>
                  TOTAL DE BOLETAS: {rows.length}
                  {rows.length !== totalCount ? ` de ${totalCount}` : ''}
                </td>
              </tr>
              <tr>
                <td colSpan={4} style={{ textAlign: 'right', padding: '6px 8px', fontWeight: 'bold', fontSize: '12pt' }}>
                  TOTAL (sin anuladas)
                </td>
                <td style={{ textAlign: 'right', padding: '6px 8px', fontWeight: 'bold', fontSize: '12pt' }}>
                  {formatMoney(total)}
                </td>
              </tr>
            </tbody>
          </table>

          <div style={{ textAlign: 'center', marginTop: '32px', fontSize: '11pt', fontWeight: 'bold' }}>
            Resumen de cuenta corriente — documento de uso interno.
          </div>

          <div
            style={{
              marginTop: '16px',
              fontSize: '9pt',
              color: '#999',
              display: 'flex',
              justifyContent: 'space-between',
            }}
          >
            <span>
              Cuenta corriente · {sellerName}
            </span>
            <span>
              © {BRAND.name} {new Date().getFullYear()}
            </span>
          </div>
        </div>
      </div>
    </div>
  )
}
