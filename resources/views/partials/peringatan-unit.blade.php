{{--
    Peringatan di halaman informasi aset (hasil Cek Aset atau pindai QR)
    untuk mahasiswa yang membuka aset milik unit/prodi lain.
    Pakai: @include('partials.peringatan-unit', ['asset' => $asset])
--}}
@php
    $penggunaUnit = auth()->user();
    $dibatasi = \App\Support\BatasUnit::berlaku($penggunaUnit);
    $bolehUnit = $dibatasi ? \App\Support\BatasUnit::bolehAset($penggunaUnit, $asset) : true;
@endphp

@if ($dibatasi && ! $bolehUnit)
    <div role="alert"
         style="display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border-radius:12px;
                background:#FFFAEB;border:1px solid #FEDF89;color:#93370D;font-size:14px;line-height:1.5">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
             stroke-linecap="round" stroke-linejoin="round" style="flex:none;margin-top:1px" aria-hidden="true">
            <path d="M12 9v4M12 17h.01"/>
            <path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>
        </svg>
        <div>
            <p style="margin:0;font-weight:600">Aset ini bukan milik program studi Anda</p>
            <p style="margin:4px 0 0">
                Aset ini milik <strong>{{ \App\Support\BatasUnit::pemilik($asset) }}</strong>.
                Mahasiswa hanya dapat meminjam aset dan barang dari unit/prodinya sendiri
                @if ($penggunaUnit->unit?->name)
                    ({{ $penggunaUnit->unit->name }})
                @endif.
                Hubungi pengelola atau laboran unit pemilik bila Anda memerlukannya.
            </p>
        </div>
    </div>
@elseif ($dibatasi && $bolehUnit && $asset->is_loanable)
    <div style="padding:12px 16px;border-radius:12px;background:#ECFDF3;border:1px solid #ABEFC6;
                color:#067647;font-size:14px;line-height:1.5">
        Aset ini milik unit/prodi Anda dan dapat diajukan peminjamannya lewat menu <strong>Peminjaman</strong>.
    </div>
@endif
