@extends('layouts.master')
@section('title')
    Mutasi Lintas Gudang
@endsection
@section('css')
    <link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}" rel="stylesheet" type="text/css" />
@endsection
@section('content')
    @component('components.breadcrumb')
        @slot('li_1')
            Master Data
        @endslot
        @slot('title')
            Mutasi Lintas Gudang
        @endslot
    @endcomponent

    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="ri-check-line me-2"></i> {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="ri-error-warning-line me-2"></i> {{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="row">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="card-title mb-0">Pindahkan Stok</h5>
                        <small class="text-muted">Mutasi stok antar gudang / ke etalase hanya memindahkan stok dan tidak masuk ke laporan kas/harian.</small>
                    </div>
                    @if(isset($defaultStorageWarehouse, $defaultDisplayWarehouse) && $defaultStorageWarehouse && $defaultDisplayWarehouse)
                        <button type="button" class="btn btn-soft-info btn-sm" id="btnPresetGudangToEtalase"
                            data-from="{{ $defaultStorageWarehouse->id }}"
                            data-to="{{ $defaultDisplayWarehouse->id }}">
                            <i class="ri-arrow-right-circle-line me-1"></i>
                            Ambil dari Gudang ({{ $defaultStorageWarehouse->name }}) → {{ $defaultDisplayWarehouse->name }}
                        </button>
                    @endif
                </div>
                <div class="card-body">
                    <form action="{{ route('warehouse.transfer.store') }}" method="POST" id="warehouseTransferForm">
                        @csrf
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label" for="from_warehouse_id">Dari Gudang (Cabang Ini) <span class="text-danger">*</span></label>
                                <select name="from_warehouse_id" id="from_warehouse_id" class="form-select" required>
                                    <option value="">-- Pilih Gudang Asal --</option>
                                    @foreach($sourceWarehouses as $wh)
                                        <option value="{{ $wh->id }}" {{ old('from_warehouse_id') == $wh->id ? 'selected' : '' }}>
                                            {{ $wh->name }} ({{ $wh->type === 'display' ? 'Etalase' : 'Gudang' }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="to_warehouse_id">Ke Gudang (Etalase / Lintas Cabang) <span class="text-danger">*</span></label>
                                <select name="to_warehouse_id" id="to_warehouse_id" class="form-select" required>
                                    <option value="">-- Pilih Gudang Tujuan --</option>
                                    @foreach($allWarehouses as $wh)
                                        <option value="{{ $wh->id }}" {{ old('to_warehouse_id') == $wh->id ? 'selected' : '' }}>
                                            {{ $wh->name }} ({{ $wh->type === 'display' ? 'Etalase' : 'Gudang' }}) — {{ $wh->hotel->name ?? 'Cabang' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="border rounded p-3 bg-light mb-3">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                <h6 class="mb-0">Pilih Barang &amp; Jumlah</h6>
                                <div class="d-flex align-items-center gap-2">
                                    <input type="text" id="inventorySearchFilter" class="form-control form-control-sm" style="min-width: 210px;" placeholder="Cari nama barang...">
                                    <button type="button" class="btn btn-success btn-sm text-nowrap" id="btnAddTransferRow">
                                        <i class="ri-add-line me-1"></i> Tambah Barang
                                    </button>
                                </div>
                            </div>

                            <div id="emptyWarehouseAlert" class="alert alert-warning py-2 px-3 fs-12 mb-3 d-none">
                                <i class="ri-information-line me-1"></i>
                                Belum ada stok tersedia di gudang asal yang dipilih.
                            </div>

                            <div id="transfer-items-container">
                                {{-- Dynamic item rows rendered by JS --}}
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="transfer_notes">Catatan (Opsional)</label>
                            <input type="text" name="notes" id="transfer_notes" class="form-control" maxlength="500" value="{{ old('notes') }}" placeholder="Contoh: Ambil stok dari gudang ke etalase shift pagi">
                        </div>

                        <button type="submit" class="btn btn-primary" data-submit-protect="true">
                            <i class="ri-arrow-left-right-line me-1"></i> Lakukan Mutasi
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">Riwayat Mutasi</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-nowrap align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>No. Transfer</th>
                                    <th>Dari</th>
                                    <th>Ke</th>
                                    <th>Barang &amp; Jumlah</th>
                                    <th>Catatan</th>
                                    <th>Petugas</th>
                                    <th>Status</th>
                                    <th>Tanggal</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($transfers as $tr)
                                <tr>
                                    <td><code>{{ $tr->transfer_number }}</code></td>
                                    <td>
                                        <span class="fw-medium">{{ $tr->fromWarehouse->name ?? '-' }}</span>
                                        @if($tr->fromWarehouse)
                                            <small class="text-muted d-block fs-11">{{ $tr->fromWarehouse->type === 'display' ? 'Etalase' : 'Gudang' }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="fw-medium">{{ $tr->toWarehouse->name ?? '-' }}</span>
                                        @if($tr->toWarehouse)
                                            <small class="text-muted d-block fs-11">
                                                {{ $tr->toWarehouse->type === 'display' ? 'Etalase' : 'Gudang' }}
                                                @if($tr->fromWarehouse && $tr->toWarehouse->hotel_id !== $tr->fromWarehouse->hotel_id)
                                                    ({{ $tr->toWarehouse->hotel->name ?? 'Lintas Cabang' }})
                                                @endif
                                            </small>
                                        @endif
                                    </td>
                                    <td style="white-space: normal; min-width: 220px;">
                                        @if($tr->items->count() > 0)
                                            <div class="d-flex flex-wrap gap-1">
                                                @foreach($tr->items as $item)
                                                    <span class="badge bg-light text-dark border">
                                                        {{ $item->inventory->name ?? 'Item #' . $item->inventory_id }}
                                                        <strong class="text-primary ms-1">×{{ $item->quantity }}</strong>
                                                    </span>
                                                @endforeach
                                            </div>
                                        @else
                                            <span class="text-muted">-</span>
                                        @endif
                                    </td>
                                    <td style="white-space: normal; max-width: 200px;">
                                        <small class="text-muted">{{ $tr->notes ?: '-' }}</small>
                                    </td>
                                    <td><small>{{ $tr->creator->name ?? '-' }}</small></td>
                                    <td>
                                        @if($tr->status == 'completed')
                                            <span class="badge bg-success">Completed</span>
                                        @elseif($tr->status == 'pending')
                                            <span class="badge bg-warning">Pending</span>
                                        @elseif($tr->status == 'in_transit')
                                            <span class="badge bg-info">In Transit</span>
                                        @else
                                            <span class="badge bg-danger">{{ $tr->status }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $tr->transfer_date ? $tr->transfer_date->format('d M Y') : '-' }}</td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">Belum ada riwayat transfer.</td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
@section('script')
<script type="text/javascript" src="https://cdn.jsdelivr.net/npm/toastify-js"></script>
<script>
    (function() {
        const inventories = @json($inventories->map(fn($inv) => [
            'id' => $inv->id,
            'name' => $inv->name,
            'stock' => (int) $inv->stock,
            'unit' => $inv->unit ?? 'pcs',
        ])->values());
        const warehouseStockMap = @json($warehouseStockMap ?? []);

        const fromSelect = document.getElementById('from_warehouse_id');
        const toSelect = document.getElementById('to_warehouse_id');
        const container = document.getElementById('transfer-items-container');
        const btnAddRow = document.getElementById('btnAddTransferRow');
        const searchInput = document.getElementById('inventorySearchFilter');
        const emptyAlert = document.getElementById('emptyWarehouseAlert');
        const presetBtn = document.getElementById('btnPresetGudangToEtalase');

        let rowIndex = 0;

        function getStockInSource(inventoryId) {
            const whId = fromSelect.value;
            if (!whId) {
                const inv = inventories.find(i => String(i.id) === String(inventoryId));
                return inv ? inv.stock : 0;
            }
            const whStocks = warehouseStockMap[whId] || {};
            return Number(whStocks[inventoryId] ?? 0);
        }

        function syncToWarehouseOptions() {
            const fromVal = fromSelect.value;
            Array.from(toSelect.options).forEach(opt => {
                if (!opt.value) return;
                opt.disabled = (opt.value === fromVal);
            });
            if (toSelect.value && toSelect.value === fromVal) {
                toSelect.value = '';
            }
        }

        function buildOptionsHtml(selectedId = '') {
            const whId = fromSelect.value;
            const query = (searchInput.value || '').trim().toLowerCase();

            // Sort available stock (>0) first when source warehouse is chosen
            const list = inventories
                .filter(inv => !query || inv.name.toLowerCase().includes(query) || String(inv.id) === String(selectedId))
                .map(inv => ({
                    ...inv,
                    available: whId ? getStockInSource(inv.id) : inv.stock,
                }))
                .sort((a, b) => {
                    if (whId && (b.available > 0) !== (a.available > 0)) {
                        return b.available > 0 ? 1 : -1;
                    }
                    return a.name.localeCompare(b.name);
                });

            let html = '<option value="">-- Pilih Barang --</option>';
            list.forEach(inv => {
                const isSelected = String(inv.id) === String(selectedId);
                const isEmpty = Boolean(whId) && inv.available <= 0;
                const stockLabel = whId
                    ? (isEmpty ? 'Stok di gudang asal: 0 (Kosong)' : `Stok tersedia: ${inv.available} ${inv.unit}`)
                    : `Total stok: ${inv.stock} ${inv.unit}`;
                html += `<option value="${inv.id}" ${isSelected ? 'selected' : ''} ${isEmpty && !isSelected ? 'disabled' : ''}>${escapeHtml(inv.name)} — ${escapeHtml(stockLabel)}</option>`;
            });
            return html;
        }

        function escapeHtml(str) {
            return String(str).replace(/[&<>"']/g, s => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            }[s]));
        }

        function updateRowStockHint(rowEl) {
            const selectEl = rowEl.querySelector('.transfer-item-select');
            const qtyEl = rowEl.querySelector('.transfer-item-qty');
            const badgeEl = rowEl.querySelector('.transfer-stock-hint');
            const invId = selectEl.value;
            const whId = fromSelect.value;

            if (!invId) {
                badgeEl.textContent = '';
                qtyEl.removeAttribute('max');
                return;
            }

            const avail = getStockInSource(invId);
            if (whId) {
                badgeEl.textContent = `Tersedia: ${avail}`;
                badgeEl.className = 'transfer-stock-hint small fw-medium ' + (avail > 0 ? 'text-success' : 'text-danger');
                qtyEl.max = Math.max(1, avail);
                if (avail > 0 && Number(qtyEl.value) > avail) {
                    qtyEl.value = avail;
                }
            } else {
                badgeEl.textContent = `Total stok: ${avail}`;
                badgeEl.className = 'transfer-stock-hint small text-muted';
                qtyEl.removeAttribute('max');
            }
        }

        function checkEmptyWarehouseWarning() {
            const whId = fromSelect.value;
            if (!whId) {
                emptyAlert.classList.add('d-none');
                return;
            }
            const whStocks = warehouseStockMap[whId] || {};
            const hasAny = Object.values(whStocks).some(v => Number(v) > 0);
            emptyAlert.classList.toggle('d-none', hasAny);
        }

        function refreshAllRows() {
            syncToWarehouseOptions();
            checkEmptyWarehouseWarning();
            const rows = container.querySelectorAll('.transfer-item-row');
            rows.forEach(rowEl => {
                const selectEl = rowEl.querySelector('.transfer-item-select');
                const currentVal = selectEl.value;
                selectEl.innerHTML = buildOptionsHtml(currentVal);
                updateRowStockHint(rowEl);
            });
            updateRemoveButtons();
        }

        function updateRemoveButtons() {
            const rows = container.querySelectorAll('.transfer-item-row');
            rows.forEach(rowEl => {
                const btn = rowEl.querySelector('.btn-remove-row');
                btn.disabled = rows.length <= 1;
            });
        }

        function addRow(selectedId = '', qty = 1) {
            const idx = rowIndex++;
            const row = document.createElement('div');
            row.className = 'row g-2 align-items-end mb-2 transfer-item-row';
            row.innerHTML = `
                <div class="col-md-7">
                    <label class="form-label small mb-1">Barang</label>
                    <select name="items[${idx}][inventory_id]" class="form-select transfer-item-select" required>
                        ${buildOptionsHtml(selectedId)}
                    </select>
                </div>
                <div class="col-md-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small mb-0">Jumlah Pindah</label>
                        <span class="transfer-stock-hint small"></span>
                    </div>
                    <input type="number" name="items[${idx}][quantity]" class="form-control transfer-item-qty" required min="1" value="${qty}">
                </div>
                <div class="col-md-2">
                    <button type="button" class="btn btn-soft-danger w-100 btn-remove-row" title="Hapus baris">
                        <i class="ri-delete-bin-line me-1"></i> Hapus
                    </button>
                </div>
            `;

            row.querySelector('.transfer-item-select').addEventListener('change', () => updateRowStockHint(row));
            row.querySelector('.btn-remove-row').addEventListener('click', () => {
                row.remove();
                updateRemoveButtons();
            });

            container.appendChild(row);
            updateRowStockHint(row);
            updateRemoveButtons();
        }

        fromSelect.addEventListener('change', refreshAllRows);
        searchInput.addEventListener('input', refreshAllRows);
        btnAddRow.addEventListener('click', () => addRow());

        if (presetBtn) {
            presetBtn.addEventListener('click', () => {
                fromSelect.value = presetBtn.dataset.from;
                refreshAllRows();
                toSelect.value = presetBtn.dataset.to;
            });
        }

        // Initialize with 1 empty row
        addRow();
        refreshAllRows();
    })();

    @if(session('success'))
        Toastify({
            text: "{{ session('success') }}",
            duration: 3000,
            close: true,
            gravity: "top",
            position: "right",
            stopOnFocus: true,
            style: { background: "linear-gradient(to right, #0ab39c, #405189)" }
        }).showToast();
    @endif

    @if(session('error'))
        Toastify({
            text: "{{ session('error') }}",
            duration: 3000,
            close: true,
            gravity: "top",
            position: "right",
            stopOnFocus: true,
            style: { background: "linear-gradient(to right, #f06548, #f7b84b)" }
        }).showToast();
    @endif

    @if($errors->any())
        @foreach($errors->all() as $error)
            Toastify({ text: "{{ $error }}", duration: 4000, close: true, gravity: "top", position: "right", stopOnFocus: true, style: { background: "linear-gradient(to right, #f06548, #f7b84b)" } }).showToast();
        @endforeach
    @endif
</script>
@endsection
