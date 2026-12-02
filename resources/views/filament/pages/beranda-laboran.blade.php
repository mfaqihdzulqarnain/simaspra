<x-filament-panels::page>

    @php
        $s = $this->stats();
        $terlambat = $this->terlambatList();
        $menunggu = $this->menungguList();
        $siap = $this->siapAmbilList();
        $tempo = $this->jatuhTempoList();

        $loanUrl = fn ($l) => \App\Filament\Resources\Loans\LoanResource::getUrl('view', ['record' => $l]);
        $kodeAlat = fn ($l) => $l->items->pluck('asset.code')->filter()->implode(', ') ?: '—';

        $baris = 'display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;'
            . 'gap:12px;padding:12px 0;border-bottom:1px solid rgba(128,128,128,.18)';
        $judul = 'margin:0;font-size:14px;font-weight:600';
        $sub = 'margin:2px 0 0;font-size:12px;opacity:.65';
        $aksi = 'display:flex;gap:8px;flex-shrink:0';
    @endphp

    {{-- Pilih laboratorium & periode tren --}}
    @php
        $opsiLab = $this->labOptions();
        $namaLab = $this->namaLab();
    @endphp

    @if (! empty($opsiLab))
        <x-filament::section compact>
            {{ $this->form }}
        </x-filament::section>
    @else
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <x-slot name="heading">Belum ditugaskan ke laboratorium</x-slot>
            <x-slot name="description">
                Hubungi Bagian Sarana dan Prasarana untuk penugasan.
            </x-slot>
        </x-filament::section>
    @endif

    {{-- Kartu ringkas --}}
    @php
        $tempoTerlambat = $s['terlambat'] + $s['hari_ini'];
        $aktif = $s['siap_ambil'] + $s['dipinjam'];

        $kartu = [
            [
                'label' => 'Total Aset',
                'nilai' => $s['total_aset'],
                'ket' => $namaLab ? 'Di '.$namaLab : 'Di '.count($opsiLab).' laboratorium',
                'nada' => 'primary',
                'ikon' => 'heroicon-o-cube',
            ],
            [
                'label' => 'Barang Massal',
                'nilai' => $s['massal'],
                'ket' => $s['massal_menipis'] > 0 ? $s['massal_menipis'].' stok menipis' : 'Stok aman',
                'nada' => $s['massal_menipis'] > 0 ? 'warning' : 'info',
                'ikon' => 'heroicon-o-archive-box',
            ],
            [
                'label' => 'Menunggu',
                'nilai' => $s['menunggu'],
                'ket' => 'Perlu disetujui',
                'nada' => 'warning',
                'ikon' => 'heroicon-o-clock',
            ],
            [
                'label' => 'Dipinjam',
                'nilai' => $aktif,
                'ket' => $s['siap_ambil'].' siap diambil · '.$s['dipinjam'].' sedang dipinjam',
                'nada' => 'primary',
                'ikon' => 'heroicon-o-arrow-up-tray',
            ],
            [
                'label' => 'Jatuh Tempo & Terlambat',
                'nilai' => $tempoTerlambat,
                'ket' => $s['terlambat'].' terlambat · '.$s['hari_ini'].' jatuh tempo hari ini',
                'nada' => $s['terlambat'] > 0 ? 'danger' : 'warning',
                'ikon' => 'heroicon-o-exclamation-triangle',
            ],
            [
                'label' => 'Kerusakan',
                'nilai' => $s['kerusakan'],
                'ket' => 'Belum ditindak',
                'nada' => 'danger',
                'ikon' => 'heroicon-o-wrench-screwdriver',
            ],
        ];
    @endphp

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:1rem">
        @foreach ($kartu as $k)
            @include('filament.partials.kartu-stat', $k)
        @endforeach
    </div>

    {{-- Tren peminjaman --}}
    @php
        $tren = $this->tren();
        $maksTren = collect($tren['data'])->max('jumlah') ?: 1;
        $totalTren = collect($tren['data'])->sum('jumlah');
        $banyak = count($tren['data']) > 16;
    @endphp

    <x-filament::section icon="heroicon-o-chart-bar">
        <x-slot name="heading">Tren Peminjaman</x-slot>
        <x-slot name="description">{{ $tren['keterangan'] }} · {{ $totalTren }} peminjaman</x-slot>

        <div style="display:flex;align-items:flex-end;gap:{{ $banyak ? '3px' : '12px' }};height:150px;padding-top:10px">
            @foreach ($tren['data'] as $t)
                <div style="flex:1;min-width:0;display:flex;flex-direction:column;align-items:center;gap:6px"
                     title="{{ $t['label'] }}: {{ $t['jumlah'] }} peminjaman">
                    @if (! $banyak || $t['jumlah'] > 0)
                        <span style="font-size:{{ $banyak ? '10px' : '12px' }};font-weight:600">{{ $t['jumlah'] }}</span>
                    @endif
                    <div style="width:100%;background:{{ $tren['warna'] }};border-radius:4px 4px 0 0;
                                height:{{ max(round($t['jumlah'] / $maksTren * 100), 3) }}px;
                                opacity:{{ $t['jumlah'] > 0 ? 1 : .2 }}"></div>
                    <span style="font-size:{{ $banyak ? '9px' : '11px' }};opacity:.6;white-space:nowrap">{{ $t['label'] }}</span>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    {{-- Terlambat --}}
    @if ($terlambat->isNotEmpty())
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger">
            <x-slot name="heading">Terlambat Dikembalikan</x-slot>
            <x-slot name="description">Hubungi peminjam lewat WhatsApp.</x-slot>

            <div>
                @foreach ($terlambat as $l)
                    @php
                        $wa = \App\Support\Phone::waLink(
                            $l->borrower_phone,
                            \App\Services\ReminderService::compose($l)
                        );
                    @endphp

                    <div style="{{ $baris }}{{ $loop->last ? ';border-bottom:0' : '' }}">
                        <div style="min-width:0;flex:1">
                            <p style="{{ $judul }}">
                                {{ $l->borrower_name }}
                                @if ($l->reminders_count > 0)
                                    <span style="font-size:11px;font-weight:500;opacity:.7">
                                        · {{ $l->reminders_count }}× diingatkan
                                    </span>
                                @endif
                            </p>
                            <p style="{{ $sub }}">
                                {{ $l->loan_number }}
                                · {{ $kodeAlat($l) }}
                                · {{ $l->laboratory?->name ?? 'Umum' }}
                            </p>
                            <p style="margin:4px 0 0;font-size:12px;font-weight:600;color:#D92D20">
                                Terlambat {{ $l->late_label }}
                                <span style="font-weight:400;opacity:.75">
                                    · batas {{ $l->end_at->translatedFormat('d M, H:i') }}
                                </span>
                            </p>
                        </div>

                        <div style="{{ $aksi }}">
                            @if ($wa)
                                <x-filament::button
                                    tag="a"
                                    :href="$wa"
                                    target="_blank"
                                    color="danger"
                                    size="xs"
                                    icon="heroicon-m-chat-bubble-left-right"
                                    wire:click="catatPengingat({{ $l->id }})"
                                >
                                    Ingatkan
                                </x-filament::button>
                            @else
                                <span style="font-size:12px;opacity:.55">Nomor tidak valid</span>
                            @endif

                            <x-filament::button tag="a" :href="$loanUrl($l)" color="gray" size="xs">
                                Lihat
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    {{-- Menunggu persetujuan --}}
    @if ($menunggu->isNotEmpty())
        <x-filament::section icon="heroicon-o-clock" icon-color="warning">
            <x-slot name="heading">Menunggu Persetujuan</x-slot>

            <div>
                @foreach ($menunggu as $l)
                    <div style="{{ $baris }}{{ $loop->last ? ';border-bottom:0' : '' }}">
                        <div style="min-width:0;flex:1">
                            <p style="{{ $judul }}">{{ $l->borrower_name }}</p>
                            <p style="{{ $sub }}">
                                {{ $l->loan_number }}
                                · {{ $kodeAlat($l) }}
                                · {{ $l->laboratory?->name ?? 'Umum' }}
                            </p>
                            <p style="{{ $sub }}">
                                {{ $l->start_at->translatedFormat('d M, H:i') }}
                                &ndash; {{ $l->end_at->translatedFormat('d M, H:i') }}
                            </p>
                        </div>

                        <div style="{{ $aksi }}">
                            <x-filament::button tag="a" :href="$loanUrl($l)" size="xs">
                                Proses
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    {{-- Siap diambil --}}
    @if ($siap->isNotEmpty())
        <x-filament::section icon="heroicon-o-arrow-up-tray" icon-color="info" collapsible>
            <x-slot name="heading">Siap Diambil</x-slot>
            <x-slot name="description">Sudah disetujui, menunggu peminjam datang.</x-slot>

            <div>
                @foreach ($siap as $l)
                    <div style="{{ $baris }}{{ $loop->last ? ';border-bottom:0' : '' }}">
                        <div style="min-width:0;flex:1">
                            <p style="{{ $judul }}">{{ $l->borrower_name }}</p>
                            <p style="{{ $sub }}">
                                {{ $l->loan_number }}
                                · {{ $kodeAlat($l) }}
                                · mulai {{ $l->start_at->translatedFormat('d M, H:i') }}
                            </p>
                        </div>

                        <div style="{{ $aksi }}">
                            <x-filament::button tag="a" :href="$loanUrl($l)" color="gray" size="xs">
                                Serahkan
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    {{-- Jatuh tempo hari ini --}}
    @if ($tempo->isNotEmpty())
        <x-filament::section icon="heroicon-o-calendar-days" icon-color="warning" collapsible collapsed>
            <x-slot name="heading">Jatuh Tempo Hari Ini</x-slot>

            <div>
                @foreach ($tempo as $l)
                    <div style="{{ $baris }}{{ $loop->last ? ';border-bottom:0' : '' }}">
                        <div style="min-width:0;flex:1">
                            <p style="{{ $judul }}">{{ $l->borrower_name }}</p>
                            <p style="{{ $sub }}">
                                {{ $l->loan_number }}
                                · {{ $kodeAlat($l) }}
                                · kembali pukul {{ $l->end_at->format('H:i') }}
                            </p>
                        </div>

                        <div style="{{ $aksi }}">
                            <x-filament::button tag="a" :href="$loanUrl($l)" color="gray" size="xs">
                                Lihat
                            </x-filament::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    {{-- Kosong --}}
    @if ($terlambat->isEmpty() && $menunggu->isEmpty() && $siap->isEmpty() && $tempo->isEmpty())
        @php
            $adaPinjaman = ($s['dipinjam'] + $s['siap_ambil'] + $s['menunggu'] + $s['terlambat']) > 0;
            $tempat = $namaLab ?? 'seluruh laboratorium';
        @endphp

        <x-filament::section>
            <div style="text-align:center;padding:36px 20px">
                @if ($adaPinjaman)
                    <p style="margin:0;font-size:15px;font-weight:600">Tidak ada yang perlu ditangani</p>
                    <p style="margin:6px 0 0;font-size:13px;opacity:.65">
                        {{ $s['dipinjam'] }} peminjaman di {{ $tempat }} berjalan sesuai jadwal.
                    </p>
                @else
                    <p style="margin:0;font-size:15px;font-weight:600">Belum ada peminjaman berjalan</p>
                    <p style="margin:6px 0 0;font-size:13px;opacity:.65">
                        Tidak ada permohonan baru maupun alat yang sedang dipinjam di {{ $tempat }}.
                    </p>
                @endif
            </div>
        </x-filament::section>
    @endif

</x-filament-panels::page>