@extends('layouts.app')
@section('title', 'Jadwal Shift')
@section('breadcrumb')Kehadiran / <span>Jadwal Shift</span>@endsection

@push('styles')
<style>
    .shift-layout-grid {
        display: grid;
        grid-template-columns: 340px minmax(0, 1fr);
        gap: 20px;
        align-items: start;
    }
    .shift-list-header {
        flex-wrap: wrap;
        gap: 10px;
    }
    .shift-action-col {
        position: sticky;
        right: 0;
        background: #fff;
        box-shadow: -4px 0 8px rgba(0, 0, 0, 0.04);
        white-space: nowrap;
    }
    .shift-bulk-bar {
        display: none;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 10px 16px;
        background: #fef2f2;
        border-bottom: 1px solid #fecaca;
    }
    .shift-bulk-bar.show {
        display: flex;
    }
    @media (max-width: 900px) {
        .shift-layout-grid {
            grid-template-columns: minmax(0, 1fr);
        }
    }
</style>
@endpush

@section('content')
<div style="font-size:22px;font-weight:800;color:var(--gray-900);margin-bottom:4px">Jadwal Shift</div>
<div style="font-size:13px;color:var(--gray-400);margin-bottom:24px">Kelola jadwal shift pegawai</div>

<div class="shift-layout-grid">

    {{-- Form Tambah --}}
    <div class="card" style="align-self:start">
        <div class="card-header">
            <span><i class="bi bi-plus-circle me-2" style="color:var(--primary)"></i>Penetapan Shift</span>
        </div>
        <div class="card-body">
        @if(!auth()->user()->canManageShift())
            <div style="text-align:center;padding:32px 16px">
                <i class="bi bi-clock-history" style="font-size:40px;color:#94a3b8;display:block;margin-bottom:12px"></i>
                <div style="font-weight:700;font-size:15px;color:#374151;margin-bottom:6px">Absensi Normal</div>
                <div style="font-size:13px;color:#64748b;line-height:1.6">
                    Anda terdaftar sebagai pegawai <strong>absensi normal</strong>.<br>
                    Jadwal shift mandiri hanya tersedia untuk pegawai Shift dan unit IT / SIMRS.<br>
                    Hubungi admin untuk mengubah jenis absensi.
                </div>
            </div>
        @else
            <form action="{{ route('shift.store') }}" method="POST">
                @csrf
                @if(auth()->user()->isAdmin())
                <div class="form-group">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                        <label class="form-label" style="margin-bottom:0">Pilih Pegawai</label>
                        <button type="button" onclick="selectAllUsers()" class="btn btn-outline" style="font-size:10px;padding:2px 6px;border-radius:4px">Pilih Semua</button>
                    </div>
                    <select name="user_ids[]" id="userSelect" class="form-control form-select" multiple style="height: 120px" required>
                        @foreach($users as $u)
                        <option value="{{ $u->id }}">{{ $u->name }} ({{ $u->unit ?? '-' }})</option>
                        @endforeach
                    </select>
                    <div class="form-text">Tahan Ctrl/Cmd untuk memilih lebih dari satu</div>
                </div>
                @endif

                @php
                    $defaultTanggal = ((int)$bulan === (int)date('n') && (int)$tahun === (int)date('Y'))
                        ? date('Y-m-d')
                        : sprintf('%04d-%02d-01', $tahun, $bulan);
                @endphp
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px">
                    <div class="form-group" style="margin-bottom:0">
                        <label class="form-label">Tanggal Mulai</label>
                        <input type="date" name="tanggal_mulai" class="form-control"
                            value="{{ old('tanggal_mulai', $defaultTanggal) }}" required onchange="syncEndDate()">
                    </div>
                    <div class="form-group" style="margin-bottom:0">
                        <label class="form-label">Tanggal Selesai</label>
                        <input type="date" name="tanggal_selesai" id="tanggalSelesai" class="form-control"
                            value="{{ old('tanggal_selesai', $defaultTanggal) }}" required>
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px">
                    <div class="form-check" style="display:flex;align-items:center;padding:10px;border:1.5px solid var(--gray-200);border-radius:10px;background:var(--gray-50)">
                        <input class="form-check-input" type="checkbox" name="skip_sabtu" id="skipSabtu" style="margin-right:10px;width:18px;height:18px">
                        <label class="form-check-label" for="skipSabtu" style="font-size:12px;font-weight:600;margin-bottom:0">Lewati Sabtu</label>
                    </div>
                    <div class="form-check" style="display:flex;align-items:center;padding:10px;border:1.5px solid var(--gray-200);border-radius:10px;background:var(--gray-50)">
                        <input class="form-check-input" type="checkbox" name="skip_minggu" id="skipMinggu" style="margin-right:10px;width:18px;height:18px">
                        <label class="form-check-label" for="skipMinggu" style="font-size:12px;font-weight:600;margin-bottom:0">Lewati Minggu</label>
                    </div>
                </div>

                <div class="form-check" style="display:flex;align-items:center;padding:10px;border:1.5px solid var(--gray-200);border-radius:10px;background:var(--gray-50);margin-bottom:18px">
                    <input class="form-check-input" type="checkbox" name="skip_libur" id="skipLibur" style="margin-right:10px;width:18px;height:18px">
                    <label class="form-check-label" for="skipLibur" style="font-size:12px;font-weight:600;margin-bottom:0">Lewati Hari Libur Nasional (Tanggal Merah)</label>
                </div>

                <div class="form-group">
                    <label class="form-label">Jenis Shift</label>
                    <select name="jenis_shift" class="form-control form-select" id="jenisShift" onchange="setJam()" required>
                        <option value="pagi">🌅 Pagi (08:00 - 14:00 / 16:00)</option>
                        <option value="siang" {{ auth()->user()->isItUnit() ? 'selected' : '' }}>☀️ Siang IT / Pelayanan (14:00 - 21:00)</option>
                        <option value="malam">🌙 Malam (21:00 - 07:00)</option>
                    </select>
                    <div class="form-text" style="font-size:11.5px;color:#0369a1;margin-top:4px">
                        <i class="bi bi-info-circle"></i> Mendukung hingga <strong>2 shift berbeda</strong> di tanggal yang sama (mis. Pagi + Siang). Simpan shift pertama, lalu input shift kedua dengan jenis berbeda.
                    </div>
                    @if(auth()->user()->isItUnit() || auth()->user()->isAdmin())
                    <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">
                        <button type="button" onclick="setPresetIt('siang')" class="btn btn-outline" style="font-size:11px;padding:3px 8px;border-radius:6px">⚡ Preset Shift Siang IT (14:00-21:00)</button>
                        <button type="button" onclick="setPresetIt('oncall')" class="btn btn-outline" style="font-size:11px;padding:3px 8px;border-radius:6px">🛠️ Preset On-Call Sabtu/Minggu (Pagi - 06:00 Pagi)</button>
                    </div>
                    @endif
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                    <div class="form-group">
                        <label class="form-label">Jam Masuk</label>
                        <input type="time" name="jam_masuk" id="jamMasuk" class="form-control" value="08:00" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Jam Keluar</label>
                        <input type="time" name="jam_keluar" id="jamKeluar" class="form-control" value="16:00" required>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Keterangan <span style="color:var(--gray-400);font-weight:400">(opsional)</span></label>
                    <input type="text" name="keterangan" class="form-control" placeholder="Catatan tambahan..."
                        value="{{ old('keterangan') }}">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;padding:11px">
                    <i class="bi bi-save"></i> Simpan Shift
                </button>
            </form>
        @endif
        </div>
    </div>

    {{-- Daftar Shift --}}
    <div class="card">
        <div class="card-header shift-list-header">
            <span><i class="bi bi-calendar3 me-2" style="color:var(--primary)"></i>Daftar Shift</span>
            <form style="display:flex;gap:8px">
                <select name="bulan" class="form-control form-select" style="width:130px;padding:6px 10px;font-size:13px" onchange="this.form.submit()">
                    @for($i=1;$i<=12;$i++)
                    <option value="{{ $i }}" {{ $bulan==$i?'selected':'' }}>
                        {{ \Carbon\Carbon::create(null,$i)->locale('id')->isoFormat('MMMM') }}
                    </option>
                    @endfor
                </select>
                <select name="tahun" class="form-control form-select" style="width:90px;padding:6px 10px;font-size:13px" onchange="this.form.submit()">
                    @for($y=date('Y');$y<=date('Y')+1;$y++)
                    <option value="{{ $y }}" {{ $tahun==$y?'selected':'' }}>{{ $y }}</option>
                    @endfor
                </select>
            </form>
        </div>
        @if($shifts->isNotEmpty())
        <form id="bulkDeleteForm" action="{{ route('shift.bulk-destroy') }}" method="POST"
            onsubmit="return confirm('Hapus semua jadwal shift yang dipilih?')">
            @csrf
            <div id="shiftBulkBar" class="shift-bulk-bar">
                <span style="font-size:13px;font-weight:600;color:#991b1b">
                    <span id="shiftSelectedCount">0</span> jadwal dipilih
                </span>
                <button type="submit" class="btn btn-sm" style="background:#dc2626;color:#fff;border:none;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:600">
                    <i class="bi bi-trash me-1"></i> Hapus Terpilih
                </button>
            </div>
        </form>
        @endif
        <div style="overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th style="width:36px">
                            @if($shifts->isNotEmpty())
                            <input type="checkbox" id="checkAllShifts" onchange="toggleAllShifts(this)" style="width:16px;height:16px;cursor:pointer">
                            @endif
                        </th>
                        <th>Tanggal</th>
                        @if(auth()->user()->isAdmin())<th>Pegawai</th>@endif
                        <th>Shift</th>
                        <th>Jam Masuk</th>
                        <th>Jam Keluar</th>
                        <th>Keterangan</th>
                        <th class="shift-action-col">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @php
                        $shiftCountByUserDate = $shifts->groupBy(fn($s) => $s->user_id . '|' . \Carbon\Carbon::parse($s->tanggal)->format('Y-m-d'))->map->count();
                    @endphp
                    @forelse($shifts as $shift)
                    @php
                        $shiftColors = ['pagi'=>['#fff7ed','#c2410c'], 'siang'=>['#eff6ff','#1d4ed8'], 'malam'=>['#1e1b4b','#a5b4fc']];
                        $sc = $shiftColors[$shift->jenis_shift] ?? ['#f3f4f6','#374151'];
                        $userDateKey = $shift->user_id . '|' . \Carbon\Carbon::parse($shift->tanggal)->format('Y-m-d');
                        $isDoubleShift = ($shiftCountByUserDate[$userDateKey] ?? 0) >= 2;
                    @endphp
                    <tr>
                        <td>
                            <input type="checkbox" name="shift_ids[]" value="{{ $shift->id }}" form="bulkDeleteForm"
                                class="shift-checkbox" onchange="updateBulkDeleteBar()" style="width:16px;height:16px;cursor:pointer">
                        </td>
                        <td style="font-weight:600;white-space:nowrap">
                            {{ \Carbon\Carbon::parse($shift->tanggal)->locale('id')->isoFormat('ddd, D MMM Y') }}
                            @if($isDoubleShift)
                            <span style="margin-left:6px;background:#fef3c7;color:#92400e;padding:2px 7px;border-radius:10px;font-size:10px;font-weight:700">2 Shift</span>
                            @endif
                        </td>
                        @if(auth()->user()->isAdmin())
                        <td>{{ $shift->user->name ?? '-' }}</td>
                        @endif
                        <td>
                            <span style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:20px;font-size:12px;font-weight:600;background:{{ $sc[0] }};color:{{ $sc[1] }}">
                                {{ ucfirst($shift->jenis_shift) }}
                            </span>
                        </td>
                        <td style="font-weight:600">{{ $shift->jam_masuk }}</td>
                        <td style="font-weight:600">{{ $shift->jam_keluar }}</td>
                        <td style="color:var(--gray-400);font-size:12px">{{ $shift->keterangan ?? '-' }}</td>
                        <td class="shift-action-col">
                            <form action="{{ route('shift.destroy', $shift) }}" method="POST"
                                onsubmit="return confirm('Hapus shift ini?')">
                                @csrf @method('DELETE')
                                <button class="btn btn-icon btn-outline btn-sm" title="Hapus shift" style="color:#dc2626;border-color:#fecaca">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="8" style="text-align:center;padding:48px;color:var(--gray-400)">
                            <i class="bi bi-calendar-x" style="font-size:36px;display:block;margin-bottom:10px;opacity:.3"></i>
                            Tidak ada shift pada periode ini
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

@push('scripts')
<script>
const shiftMap = { pagi:['08:00','14:00'], siang:['14:00','21:00'], malam:['21:00','07:00'] };

function setPresetIt(mode) {
    const sel = document.getElementById('jenisShift');
    const ket = document.getElementsByName('keterangan')[0];
    if (mode === 'siang') {
        sel.value = 'siang';
        document.getElementById('jamMasuk').value = '14:00';
        document.getElementById('jamKeluar').value = '21:00';
        if (ket && (!ket.value || ket.value.includes('On-Call'))) ket.value = 'Shift Siang IT (14:00 - 21:00)';
    } else if (mode === 'oncall') {
        sel.value = 'pagi';
        document.getElementById('jamMasuk').value = '08:00';
        document.getElementById('jamKeluar').value = '06:00';
        if (ket) ket.value = 'On-Call IT Sabtu/Minggu (08:00 - 06:00 Pagi)';
    }
}

function setJam() {
    const v = document.getElementById('jenisShift').value;
    const dateInput = document.getElementsByName('tanggal_mulai')[0].value;
    
    document.getElementById('jamMasuk').value = shiftMap[v][0];
    
    let jamKeluar = shiftMap[v][1];
    
    // Logika Khusus Jumat (Pagi)
    if (v === 'pagi' && dateInput) {
        const day = new Date(dateInput).getDay();
        if (day === 5) { // 5 = Jumat
            jamKeluar = '16:30';
        }
    }
    
    document.getElementById('jamKeluar').value = jamKeluar;
}

function selectAllUsers() {
    const select = document.getElementById('userSelect');
    if (!select) return;
    for (let i = 0; i < select.options.length; i++) {
        select.options[i].selected = true;
    }
}

function syncEndDate() {
    const start = document.getElementsByName('tanggal_mulai')[0].value;
    const endInput = document.getElementById('tanggalSelesai');
    if (start) {
        endInput.min = start;
        if (!endInput.value || endInput.value < start) {
            endInput.value = start;
        }
    }
}

function toggleAllShifts(master) {
    document.querySelectorAll('.shift-checkbox').forEach(cb => {
        cb.checked = master.checked;
    });
    updateBulkDeleteBar();
}

function updateBulkDeleteBar() {
    const checkboxes = document.querySelectorAll('.shift-checkbox');
    const checked = document.querySelectorAll('.shift-checkbox:checked').length;
    const bar = document.getElementById('shiftBulkBar');
    const countEl = document.getElementById('shiftSelectedCount');
    const master = document.getElementById('checkAllShifts');
    if (countEl) countEl.textContent = checked;
    if (bar) bar.classList.toggle('show', checked > 0);
    if (master) {
        master.checked = checkboxes.length > 0 && checked === checkboxes.length;
        master.indeterminate = checked > 0 && checked < checkboxes.length;
    }
}

// Init min date for end date
document.addEventListener('DOMContentLoaded', () => {
    syncEndDate(); setJam();
});
</script>
@endpush
@endsection
