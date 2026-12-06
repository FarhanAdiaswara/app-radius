<!DOCTYPE html>
<html>
<head>
  <title>Voucher-RADIUS-{{ $branding['hotspot_name'] }}-{{ $batchLabel }}</title>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta http-equiv="pragma" content="no-cache" />
  <script src="{{ asset('js/qrious.min.js') }}"></script>
  <style>
body {
  color: #000000;
  background-color: #FFFFFF;
  font-size: 14px;
  font-family: 'Helvetica', arial, sans-serif;
  margin: 0px;
  -webkit-print-color-adjust: exact;
  print-color-adjust: exact;
}
table.voucher {
  display: inline-block;
  border: 2px solid black;
  margin: 2px;
}
@page {
  size: auto;
  margin-left: 7mm;
  margin-right: 3mm;
  margin-top: 9mm;
  margin-bottom: 3mm;
}
@media print {
  .no-print { display: none !important; }
  table { page-break-after: auto; }
  tr    { page-break-inside: avoid; page-break-after: auto; }
  td    { page-break-inside: avoid; page-break-after: auto; }
  thead { display: table-header-group; }
  tfoot { display: table-footer-group; }
}
#num {
  float: right;
  display: inline-block;
}
.qrc {
  width: 30px;
  height: 30px;
  margin-top: 1px;
}
.no-print-bar {
  position: sticky;
  top: 0;
  z-index: 9999;
  background: #0f172a;
  color: #f8fafc;
  padding: 8px 14px;
  font-family: 'Segoe UI', Arial, sans-serif;
  font-size: 12px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  border-bottom: 1px solid #1e293b;
}
.no-print-bar a,
.no-print-bar button,
.no-print-bar select {
  font-size: 12px;
  padding: 5px 10px;
  border-radius: 6px;
  border: 1px solid #334155;
  background: #1e293b;
  color: #f8fafc;
  text-decoration: none;
  cursor: pointer;
}
.no-print-bar .btn-print {
  background: #4f46e5;
  border-color: #4f46e5;
  font-weight: 600;
}
  </style>
  @if (!empty($safeTemplateCss))
  <style>
{!! $safeTemplateCss !!}
  </style>
  @endif
</head>
<body{!! count($renderedCards) > 0 && $autoPrint ? ' onload="window.print()"' : '' !!}>
  <div class="no-print no-print-bar">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <a href="{{ route('radius.users') }}">&larr; Kembali</a>
      <strong>{{ count($renderedCards) }} Voucher</strong>
      <span style="opacity:0.7;">({{ $batchLabel }})</span>
      @if (!empty($skippedUsedCount))
        <span style="background:#92400e;color:#fef3c7;padding:2px 8px;border-radius:999px;font-size:11px;">
          {{ $skippedUsedCount }} voucher sudah terpakai dilewati
        </span>
      @endif
    </div>
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
      <select onchange="updateParam('template', this.value)">
        @foreach ($templates as $tpl)
          <option value="{{ $tpl->slug }}" {{ $activeTemplate && $activeTemplate->id === $tpl->id ? 'selected' : '' }}>
            {{ $tpl->name }}
          </option>
        @endforeach
      </select>
      <button type="button" onclick="updateParam('qr', '{{ $showQr ? '0' : '1' }}')">
        QR: {{ $showQr ? 'ON' : 'OFF' }}
      </button>
      <button type="button" class="btn-print" onclick="window.print()">Cetak Sekarang</button>
    </div>
  </div>
  <script class="no-print">
    function updateParam(key, value) {
      var url = new URL(window.location.href);
      url.searchParams.set(key, value);
      url.searchParams.set('autoprint', '0');
      window.location.href = url.toString();
    }
  </script>

  @if (count($renderedCards) === 0)
    <div style="padding:36px 24px;font-family:'Segoe UI',Arial,sans-serif;text-align:center;">
      <h3 style="margin:0 0 8px;color:#0f172a;">Tidak dapat mencetak voucher</h3>
      <p style="color:#dc2626;font-size:13px;font-weight:600;margin:0 0 16px;">
        {{ $printError ?? 'Silakan pilih salah satu Comment / Batch terlebih dahulu sebelum mencetak voucher.' }}
      </p>
      <a href="{{ route('radius.users') }}" style="display:inline-block;padding:8px 14px;background:#4f46e5;color:#fff;border-radius:8px;text-decoration:none;font-size:12px;font-weight:600;">
        &larr; Kembali ke Daftar User
      </a>
    </div>
  @else
    @foreach ($renderedCards as $cardHtml)
{!! $cardHtml !!}
    @endforeach
    <script>
      (function () {
        if (typeof QRious === 'undefined') return;
        document.querySelectorAll('canvas.qrcode[data-qr-url]').forEach(function (el) {
          var val = el.getAttribute('data-qr-url');
          if (val) {
            new QRious({ element: el, value: val, size: 256 });
          }
        });
      })();
    </script>
  @endif
</body>
</html>
