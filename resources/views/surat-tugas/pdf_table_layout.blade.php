<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>Surat Tugas</title>
    <style>
        @page {
            size: 595.3pt 841.9pt;
            /* top right bottom left */
            margin: 36pt 70.9pt 2.0cm 54.0pt;
        }

        body {
            font-family: Calibri, sans-serif;
            font-size: 11pt;
            margin: 0;
            padding: 0;
        }

        p {
            margin-top: 0cm;
            margin-right: 0cm;
            margin-bottom: 5pt;
            margin-left: 0cm;
            line-height: normal;
        }

        .text-center {
            text-align: center;
        }

        .text-justify {
            text-align: justify;
            text-justify: inter-word;
        }

        .bold {
            font-weight: bold;
        }

        .italic {
            font-style: italic;
        }

        .arial {
            font-family: Arial, sans-serif;
        }

        .f14 {
            font-size: 14pt;
        }

        .f16 {
            font-size: 16pt;
        }

        .f12 {
            font-size: 12pt;
        }

        .f10 {
            font-size: 10pt;
        }

        .f9 {
            font-size: 9pt;
        }

        /* Table Layout Helpers */
        table {
            width: 100%;
            border-collapse: collapse;
            border: none;
            margin-bottom: 0;
        }

        td {
            vertical-align: top;
            padding: 0;
            border: none;
        }

        .label-col {
            width: 85pt;
            /* Menimbang, Mengingat, etc */
        }

        .colon-col {
            width: 15pt;
            text-align: center;
        }

        .number-col {
            width: 20pt;
        }

        /* A4 Preview Container - ONLY for browser preview */
        .preview-container {
            @if($is_preview)
                max-width: 210mm;
                min-height: 297mm;
                margin: 20px auto;
                /* Match @page margins */
                padding: 51.05pt 70.9pt 1cm 54pt;
                background: white;
                box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
            @else margin: 0;
                padding: 0;
            @endif
        }

        /* Halaman Lampiran */
        .lampiran-page {
            page-break-before: always;
        }

        .lampiran-meta {
            width: 100%;
            margin-bottom: 10pt;
            font-family: Arial, sans-serif;
            font-size: 11pt;
        }

        .lampiran-meta td {
            padding: 1pt 0;
            vertical-align: top;
        }

        .lampiran-meta-label {
            width: 125pt;
        }

        .lampiran-meta-colon {
            width: 12pt;
            text-align: center;
        }

        .lampiran-table {
            width: 100%;
            border-collapse: collapse;
            font-family: Arial, sans-serif;
            font-size: 10pt;
        }

        .lampiran-table thead {
            display: table-header-group;
        }

        .lampiran-table tr {
            page-break-inside: avoid;
        }

        .lampiran-table th,
        .lampiran-table td {
            border: 1px solid #000;
            padding: 3pt 5pt;
            vertical-align: middle;
        }

        .lampiran-table th {
            font-weight: bold;
            text-align: center;
        }

        .lampiran-table .col-no {
            width: 32pt;
            text-align: center;
        }

        .lampiran-table .col-nama {
            text-align: left;
        }

        .lampiran-table .col-jabatan {
            width: 125pt;
            text-align: center;
        }

        .lampiran-table .col-tugas {
            width: 130pt;
            text-align: center;
        }

        .lampiran-table .col-num-row th {
            font-size: 8.5pt;
            font-weight: normal;
            text-align: center;
        }
    </style>
</head>

<body>

    <div class="preview-container">
        {{-- Header Logo --}}
        <div class="text-center" style="margin-bottom: 8pt;">
            <img src="{{ $logoBase64 }}" alt="Logo BPS" style="width:55pt; height:48pt; display: inline-block;">
            <br>
            <div style="margin-top: 3pt;">
                <b class="italic"><span class="f14 arial">BADAN PUSAT STATISTIK KABUPATEN DEMAK</span></b>
            </div>
        </div>

        <div class="text-center">
            <p class="p-normal" style="margin-bottom: 0;"><b><span class="f16 arial">SURAT TUGAS</span></b></p>
            <p class="p-normal" style="margin-bottom: 4pt;">
                <span class="f12 arial">NOMOR: {{ $surat->nomor_surat }}</span>
            </p>
        </div>

        <div style="height: 6pt;"></div>

        {{-- Menimbang --}}
        <table>
            <tr>
                <td class="label-col"><span class="f12 arial">Menimbang</span></td>
                <td class="colon-col"><span class="f12 arial">:</span></td>
                <td class="number-col"><span class="f12 arial">a.</span></td>
                <td class="text-justify"><span class="f12 arial">bahwa berdasarkan
                        {{ $surat->survey?->dasar_surat ?? '-' }};</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">b.</span></td>
                <td class="text-justify"><span class="f12 arial">bahwa berdasarkan sebagaimana dimaksud pada huruf a,
                        perlu menugaskan nama tersebut dalam surat tugas ini untuk melaksanakan
                        {{ $surat->keperluan }}.</span></td>
            </tr>
        </table>

        <div style="height: 5pt;"></div>

        {{-- Mengingat --}}
        <table>
            <tr>
                <td class="label-col"><span class="f12 arial">Mengingat</span></td>
                <td class="colon-col"><span class="f12 arial">:</span></td>
                <td class="number-col"><span class="f12 arial">1.</span></td>
                <td class="text-justify"><span class="f12 arial">Undang-Undang Nomor 16 Tahun 1997 tentang
                        Statistik;</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">2.</span></td>
                <td class="text-justify"><span class="f12 arial">Undang-Undang Nomor 43 Tahun 2009 tentang Badan Pusat
                        Statistik;</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">3.</span></td>
                <td class="text-justify"><span class="f12 arial">Peraturan Presiden Nomor 86 Tahun 2007 tentang Badan
                        Pusat Statistik;</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">4.</span></td>
                <td class="text-justify"><span class="f12 arial">Peraturan Pemerintah Nomor 28 Tahun 2012 tentang
                        Pelaksanaan Undang-Undang Nomor 43 Tahun 2009 tentang Kearsipan;</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">5.</span></td>
                <td class="text-justify"><span class="f12 arial">Peraturan Badan Pusat Statistik Nomor 5 Tahun 2023
                        tentang Organisasi dan Tata Kerja Badan Pusat Statistik Provinsi dan Badan Pusat Statistik
                        Kabupaten/Kota.</span></td>
            </tr>
        </table>

        <div style="height: 6pt;"></div>

        <div class="text-center" style="margin-bottom: 5pt;">
            <b><span class="f12 arial">Memberi Perintah/Tugas :</span></b>
        </div>

        {{-- Kepada --}}
        <table>
            <tr>
                <td class="label-col"><span class="f12 arial">Kepada</span>
                </td>
                <td class="colon-col"><span class="f12 arial">:</span></td>
                <td style="width: 50pt;"><span class="f12 arial">Nama</span></td>
                <td style="width: 10pt;" class="text-center"><span class="f12 arial">:</span></td>
                <td><b><span class="f12 arial">{{ $surat->user->profile->full_name ?? $surat->user->name }}</span></b>
                </td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">Jabatan</span></td>
                <td class="text-center"><span class="f12 arial">:</span></td>
                <td><span class="f12 arial">{{ $surat->jabatan }}</span></td>
            </tr>
        </table>

        <br>

        {{-- Untuk --}}
        <table>
            <tr>
                <td class="label-col"><span class="f12 arial">Untuk</span></td>
                <td class="colon-col"><span class="f12 arial">:</span></td>
                <td class="number-col"><span class="f12 arial">1.</span></td>
                <td class="text-justify"><span class="f12 arial">Melaksanakan {{ $surat->keperluan }} tanggal
                        {{ $periode }} di {{ $surat->tempat_tugas ?? '-' }}.</span></td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td><span class="f12 arial">2.</span></td>
                <td class="text-justify"><span class="f12 arial">Melaksanakan tugas dengan seksama dan penuh rasa
                        tanggung jawab.</span></td>
            </tr>
        </table>

        <div style="height: 10pt;"></div>

        {{-- TTD --}}
        <table style="width: 100%;">
            <tr>
                <td style="width: 50%;"></td>
                <td class="text-center">
                    <span class="f12 arial">Demak, {{ $surat->tanggal->translatedFormat('d F Y') }}</span><br>
                    <span class="f12 arial">{!! nl2br(e($surat->signer_title)) !!},</span><br>
                    @if($surat->status === 'approved' && $qrBase64)
                        <br>
                        <img src="{{ $qrBase64 }}" width="60pt" height="60pt" alt="QR"><br>
                        <br>
                    @else
                        <div style="margin: 8pt auto; padding: 10pt; border: 1px dashed #ef4444; border-radius: 4px; width: 170pt; background-color: #fef2f2;">
                            <span style="font-family: Arial, sans-serif; font-size: 8pt; color: #dc2626; font-weight: bold;">
                                [ DRAFT - MENUNGGU PERSETUJUAN ]
                            </span>
                        </div>
                    @endif
                    <b><span class="f12 arial">{{ $surat->signer_name }}</span></b>
                </td>
            </tr>
        </table>

    </div>

    @if($surat->lampiranUsers->isNotEmpty())
        <div class="preview-container lampiran-page">
            <table class="lampiran-meta">
                <tr>
                    <td class="lampiran-meta-label">Lampiran Surat Tugas</td>
                    <td class="lampiran-meta-colon">:</td>
                    <td>{{ $surat->keperluan }}</td>
                </tr>
                <tr>
                    <td class="lampiran-meta-label">Nomor</td>
                    <td class="lampiran-meta-colon">:</td>
                    <td>{{ $surat->nomor_surat }}</td>
                </tr>
                <tr>
                    <td class="lampiran-meta-label">Tanggal</td>
                    <td class="lampiran-meta-colon">:</td>
                    <td>{{ $surat->tanggal->translatedFormat('d F Y') }}</td>
                </tr>
            </table>

            <table class="lampiran-table">
                <thead>
                    <tr>
                        <th class="col-no">NO</th>
                        <th class="col-nama" style="text-align: center;">N A M A</th>
                        <th class="col-jabatan">JABATAN</th>
                        <th class="col-tugas">BERTUGAS SEBAGAI</th>
                    </tr>
                    <tr class="col-num-row">
                        <th>(1)</th>
                        <th>(2)</th>
                        <th>(3)</th>
                        <th>(4)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($surat->lampiranUsers as $member)
                        <tr>
                            <td class="col-no">{{ $loop->iteration }}</td>
                            <td class="col-nama">{{ $member->profile?->full_name ?: $member->name }}</td>
                            <td class="col-jabatan">{{ \App\Models\SuratTugas::resolveLampiranMemberJabatan($member) }}</td>
                            <td class="col-tugas">{{ $surat->jabatan ?: 'Petugas Lapangan' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Fixed Footer - positioned in the bottom margin --}}
    <div
        style="position: fixed; bottom: -38pt; left: 0; right: 0; height: 30pt; border-top: 1px solid #bbb; padding-top: 3pt;">
        <table style="width: 100%; border: none;">
            <tr>
                <td style="width: 30pt; vertical-align: middle;">
                    @if($surat->status === 'approved' && $qrBase64)
                        <img src="{{ $qrBase64 }}" width="25pt" height="25pt" alt="QR">
                    @else
                        <span style="font-size: 6pt; color: #999; font-family: Arial, sans-serif; font-weight: bold;">[DRAFT]</span>
                    @endif
                </td>
                <td style="vertical-align: middle; color: #666; padding-left: 4pt;">
                    <span class="arial italic" style="font-size: 6.5pt; line-height: 1.3;">
                        Dokumen ini telah ditandatangani secara elektronik oleh Badan Pusat Statistik Kabupaten Demak<br>
                        Pindai kode QR pada tanda tangan digital untuk menampilkan file asli dan riwayat pengesahan
                    </span>
                </td>
            </tr>
        </table>
    </div>

</body>

</html>