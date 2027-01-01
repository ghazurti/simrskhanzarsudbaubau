<?php

return [
    'latitude'  => env('ABSENSI_LATITUDE', -5.4677),
    'longitude' => env('ABSENSI_LONGITUDE', 122.6307),
    'radius'    => env('ABSENSI_RADIUS', 200),

    // Jam kantor pegawai Normal (0=Minggu, 1=Senin ... 5=Jumat, 6=Sabtu)
    'jam_kantor' => [
        1 => ['masuk' => '07:30', 'keluar' => '16:00'], // Senin
        2 => ['masuk' => '07:30', 'keluar' => '16:00'], // Selasa
        3 => ['masuk' => '07:30', 'keluar' => '16:00'], // Rabu
        4 => ['masuk' => '07:30', 'keluar' => '16:00'], // Kamis
        5 => ['masuk' => '07:30', 'keluar' => '16:30'], // Jumat
    ],

    // Hari libur mingguan pegawai Normal (Sabtu=6, Minggu=0)
    'hari_libur' => [0, 6],

    // Toleransi keterlambatan pegawai Shift (menit)
    'toleransi_menit' => (int) env('ABSENSI_TOLERANSI_MENIT', 30),

    // Toleransi keterlambatan pegawai Normal (07:30 + 30 menit = 08:00, lewat 08:00 baru terlambat)
    'toleransi_normal_menit' => (int) env('ABSENSI_TOLERANSI_NORMAL_MENIT', 30),

    // Aktifkan/nonaktifkan absensi lewat Web browser (default false = wajib APK; ubah ke true di .env jika ingin membuka absen Web)
    'web_enabled' => env('ABSENSI_WEB_ENABLED', false),

    // Daftar IP publik kantor yang diizinkan untuk absensi Web (pisahkan koma, kosong = semua IP)
    'web_allowed_ips' => env('ABSENSI_WEB_ALLOWED_IPS', ''),

    // Aktifkan/nonaktifkan fitur kamera selfie di absensi web tanpa menghapus kodenya
    'web_camera_enabled' => env('ABSENSI_WEB_CAMERA', true),

    // Batas jam pengajuan koreksi absensi per hari (format HH:MM, WITA)
    'koreksi_batas_jam' => env('ABSENSI_KOREKSI_BATAS_JAM', '22:00'),

    // Tombol scanner sidik jari USB di web (nonaktif secara default)
    'web_fingerprint_enabled' => env('ABSENSI_WEB_FINGERPRINT', false),

    // Versi minimal build APK Flutter yang diizinkan (APK lama otomatis ditolak)
    'min_app_version' => (int) env('ABSENSI_MIN_APP_VERSION', 2),
];
