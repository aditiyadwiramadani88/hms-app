@extends('layouts.master')
@section('title')
    {{ $meta['title'] }}
@endsection
@section('content')
    @component('components.breadcrumb')
        @slot('li_1')
            Operations
        @endslot
        @slot('title')
            {{ $meta['title'] }}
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
    @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <ul class="mb-0">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    {{-- Summary Cards --}}
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card card-animate mb-0">
                <div class="card-body py-3">
                    <p class="text-uppercase fw-medium text-muted fs-12 mb-1">Total Jenis Barang</p>
                    <h4 class="mb-0">{{ number_format($summary['total_items']) }}</h4>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card card-animate mb-0">
                <div class="card-body py-3">
                    <p class="text-uppercase fw-medium text-muted fs-12 mb-1">Total Stok Tersedia</p>
                    <h4 class="mb-0 text-primary">{{ number_format($summary['total_stock']) }}</h4>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card card-animate mb-0">
                <div class="card-body py-3">
                    <p class="text-uppercase fw-medium text-muted fs-12 mb-1">Stok Menipis</p>
                    <h4 class="mb-0 {{ $summary['low_stock'] > 0 ? 'text-danger' : 'text-success' }}">
                        {{ number_format($summary['low_stock']) }}
                    </h4>
                </div>
            </div>
        </div>
    </div>

    {{-- Daftar Barang --}}
    <div class="row">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="card-title mb-0">{{ $meta['title'] }}</h5>
                        <small class="text-muted">{{ $meta['subtitle'] }}</small>
                    </div>
                    @if($isAdmin ?? false)
                    <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#addOpsItemModal">
                        <i class="ri-add-line me-1"></i> Tambah Barang
                    </button>
                    @endif
                </div>
                <div class="card-body">
                    <form method="GET" action="{{ $meta['index_route'] }}" class="row g-2 mb-3">
                        <div class="col-md-5">
                            <input type="text" name="search" class="form-control form-control-sm" placeholder="Cari nama barang..." value="{{ request('search') }}">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-secondary btn-sm w-100">Cari</button>
                        </div>
                        @if(request()->filled('search'))
                        <div class="col-md-2">
                            <a href="{{ $meta['index_route'] }}" class="btn btn-soft-secondary btn-sm w-100">Reset</a>
                        </div>
                        @endif
                    </form>

                    <div class="table-responsive">
                        <table class="table table-nowrap align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 50px;">#</th>
                                    <th>Nama Barang</th>
                                    <th>Stok</th>
                                    <th>Min. Stok</th>
                                    <th>Harga Beli Terakhir</th>
                                    <th>Mutasi Cepat</th>
                                    @if($isAdmin ?? false)
                                    <th class="text-end">Aksi</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($items as $item)
                                @php
                                    $isLow = $item->min_stock > 0 && $item->stock <= $item->min_stock;
                                @endphp
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>
                                        <span class="fw-medium">{{ $item->name }}</span>
                                        <span class="badge {{ $meta['badge_class'] }} ms-1 fs-10">{{ $item->unit }}</span>
                                    </td>
                                    <td>
                                        <div>
                                            <span class="fs-15 fw-bold {{ $isLow ? 'text-danger' : 'text-dark' }}">
                                                {{ number_format($item->stock) }}
                                            </span>
                                            <small class="text-muted">{{ $item->unit }}</small>
                                            @if($isLow)
                                                <span class="badge bg-danger-subtle text-danger ms-1 fs-10">Menipis</span>
                                            @endif
                                        </div>
                                        @if($item->warehouseStocks && $item->warehouseStocks->isNotEmpty())
                                            <div class="d-flex flex-wrap gap-1 mt-1">
                                                @foreach($item->warehouseStocks as $ws)
                                                    <span class="badge {{ ($ws->warehouse->type ?? '') === 'display' ? 'bg-primary-subtle text-primary border border-primary-subtle' : 'bg-light text-dark border' }} fs-10">
                                                        {{ $ws->warehouse->name ?? 'Gudang' }}: {{ $ws->stock }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td>{{ number_format($item->min_stock) }}</td>
                                    <td>Rp {{ number_format((float) $item->purchase_price, 0, ',', '.') }}</td>
                                    <td>
                                        <div class="d-flex gap-1 flex-wrap">
                                            <button type="button"
                                                class="btn btn-soft-danger btn-sm btn-open-mutate"
                                                data-id="{{ $item->id }}"
                                                data-name="{{ $item->name }}"
                                                data-stock="{{ $item->stock }}"
                                                data-unit="{{ $item->unit }}"
                                                data-type="out"
                                                data-action="{{ route('ops.mutate', $item->id) }}">
                                                <i class="ri-subtract-line me-1"></i> Kurangi
                                            </button>
                                            @if($isAdmin ?? false)
                                            <button type="button"
                                                class="btn btn-soft-success btn-sm btn-open-mutate"
                                                data-id="{{ $item->id }}"
                                                data-name="{{ $item->name }}"
                                                data-stock="{{ $item->stock }}"
                                                data-unit="{{ $item->unit }}"
                                                data-type="in"
                                                data-action="{{ route('ops.mutate', $item->id) }}">
                                                <i class="ri-add-line me-1"></i> Tambah
                                            </button>
                                            <a href="{{ route('inventory.show', $item->id) }}" class="btn btn-soft-info btn-sm" title="Mutasi & Transfer Antar Gudang">
                                                <i class="ri-arrow-left-right-line me-1"></i> Mutasi
                                            </a>
                                            @endif
                                        </div>
                                    </td>
                                    @if($isAdmin ?? false)
                                    <td class="text-end">
                                        <button type="button"
                                            class="btn btn-soft-warning btn-sm btn-open-edit"
                                            data-id="{{ $item->id }}"
                                            data-name="{{ $item->name }}"
                                            data-unit="{{ $item->unit }}"
                                            data-min-stock="{{ $item->min_stock }}"
                                            data-purchase-price="{{ (float) $item->purchase_price }}"
                                            data-action="{{ route('ops.update', $item->id) }}"
                                            title="Edit">
                                            <i class="ri-edit-line"></i>
                                        </button>
                                        <form action="{{ route('ops.destroy', $item->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Hapus barang {{ addslashes($item->name) }}?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-soft-danger btn-sm" title="Hapus">
                                                <i class="ri-delete-bin-line"></i>
                                            </button>
                                        </form>
                                    </td>
                                    @endif
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="{{ ($isAdmin ?? false) ? 7 : 6 }}" class="text-center text-muted py-4">
                                        Belum ada barang di {{ $meta['title'] }}.
                                    </td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Riwayat Mutasi --}}
    <div class="row">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <h5 class="card-title mb-0">Riwayat Mutasi — {{ $meta['title'] }}</h5>
                    <form method="GET" action="{{ $meta['index_route'] }}" class="d-flex flex-wrap gap-2 align-items-center">
                        @if(request()->filled('search'))
                            <input type="hidden" name="search" value="{{ request('search') }}">
                        @endif
                        <select name="mutation_item_id" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                            <option value="">Semua Barang</option>
                            @foreach($items as $it)
                                <option value="{{ $it->id }}" {{ request('mutation_item_id') == $it->id ? 'selected' : '' }}>{{ $it->name }}</option>
                            @endforeach
                        </select>
                        <select name="mutation_type" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                            <option value="">Semua Tipe</option>
                            <option value="in" {{ request('mutation_type') === 'in' ? 'selected' : '' }}>Penambahan (+)</option>
                            <option value="out" {{ request('mutation_type') === 'out' ? 'selected' : '' }}>Pengurangan (-)</option>
                        </select>
                    </form>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-nowrap align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Tanggal</th>
                                    <th>Barang</th>
                                    <th>Tipe</th>
                                    <th>Jumlah</th>
                                    <th>Perubahan Stok</th>
                                    <th>Alasan / Keterangan</th>
                                    <th>Petugas</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($mutations as $mut)
                                <tr>
                                    <td><small>{{ $mut->created_at ? $mut->created_at->format('d M Y, H:i') : '-' }}</small></td>
                                    <td class="fw-medium">{{ $mut->inventory->name ?? '-' }}</td>
                                    <td>
                                        @if($mut->type === 'in')
                                            <span class="badge bg-success-subtle text-success">Penambahan</span>
                                        @elseif($mut->type === 'out')
                                            <span class="badge bg-danger-subtle text-danger">Pengurangan</span>
                                        @else
                                            <span class="badge bg-secondary-subtle text-secondary">{{ ucfirst($mut->type) }}</span>
                                        @endif
                                    </td>
                                    <td class="fw-bold {{ $mut->type === 'out' ? 'text-danger' : 'text-success' }}">
                                        {{ $mut->type === 'out' ? '-' : '+' }}{{ number_format($mut->quantity) }} {{ $mut->inventory->unit ?? '' }}
                                    </td>
                                    <td>
                                        @if($mut->stock_before !== null && $mut->stock_after !== null)
                                            <small class="text-muted">{{ $mut->stock_before }} → <strong class="text-dark">{{ $mut->stock_after }}</strong></small>
                                        @else
                                            <small class="text-muted">-</small>
                                        @endif
                                    </td>
                                    <td style="white-space: normal; max-width: 280px;">
                                        <small>{{ $mut->notes ?: '-' }}</small>
                                    </td>
                                    <td><small>{{ $mut->user->name ?? '-' }}</small></td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">Belum ada riwayat mutasi.</td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">
                        {{ $mutations->links() }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($isAdmin ?? false)
    {{-- Modal Tambah Barang --}}
    <div class="modal fade" id="addOpsItemModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form action="{{ $meta['store_route'] }}" method="POST" class="modal-content">
                @csrf
                <div class="modal-header bg-light">
                    <h5 class="modal-title"><i class="ri-add-line me-1 text-success"></i> Tambah Barang — {{ $meta['title'] }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Nama Barang <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required placeholder="Masukkan nama barang...">
                    </div>
                    <div class="row g-2">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Stok Awal</label>
                            <input type="number" name="stock" class="form-control" min="0" value="0">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Satuan</label>
                            <input type="text" name="unit" class="form-control" value="pcs" placeholder="pcs / botol / dus">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Min. Stok</label>
                            <input type="number" name="min_stock" class="form-control" min="0" value="0">
                        </div>
                    </div>
                    @if(isset($warehouses) && $warehouses->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label">Gudang Penempatan</label>
                        <select name="warehouse_id" class="form-select">
                            @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" {{ ($defaultWarehouseId ?? null) == $wh->id ? 'selected' : '' }}>
                                    {{ $wh->name }} ({{ $wh->type === 'display' ? 'Etalase' : 'Gudang' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="mb-3">
                        <label class="form-label">Harga Beli (Opsional, Rp)</label>
                        <input type="number" name="purchase_price" class="form-control" min="0" step="100" value="0">
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Catatan Stok Awal (Opsional)</label>
                        <input type="text" name="notes" class="form-control" placeholder="Contoh: Stok opname awal">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-success" data-submit-protect="true">Simpan Barang</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Modal Edit Barang --}}
    <div class="modal fade" id="editOpsItemModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form id="editOpsItemForm" method="POST" class="modal-content">
                @csrf
                @method('PUT')
                <div class="modal-header bg-light">
                    <h5 class="modal-title"><i class="ri-edit-line me-1 text-warning"></i> Edit Barang</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Nama Barang <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="edit_ops_name" class="form-control" required>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Satuan</label>
                            <input type="text" name="unit" id="edit_ops_unit" class="form-control">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Min. Stok</label>
                            <input type="number" name="min_stock" id="edit_ops_min_stock" class="form-control" min="0">
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Harga Beli (Rp)</label>
                        <input type="number" name="purchase_price" id="edit_ops_purchase_price" class="form-control" min="0" step="100">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-warning" data-submit-protect="true">Update Barang</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    {{-- Modal Mutasi Stok --}}
    <div class="modal fade" id="mutateOpsItemModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form id="mutateOpsItemForm" method="POST" class="modal-content">
                @csrf
                <div class="modal-header bg-light">
                    <h5 class="modal-title" id="mutateModalTitle">Mutasi Stok</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-light border py-2 px-3 mb-3">
                        <div class="fw-semibold" id="mutate_item_name">-</div>
                        <small class="text-muted">Stok saat ini: <strong id="mutate_item_stock">0</strong> <span id="mutate_item_unit">pcs</span></small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Tipe Mutasi <span class="text-danger">*</span></label>
                        <select name="type" id="mutate_type" class="form-select" required>
                            <option value="out">Pengurangan (-)</option>
                            @if($isAdmin ?? false)
                            <option value="in">Penambahan (+)</option>
                            @endif
                        </select>
                    </div>
                    @if(isset($warehouses) && $warehouses->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label">Gudang</label>
                        <select name="warehouse_id" id="mutate_warehouse_id" class="form-select">
                            @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" {{ ($defaultWarehouseId ?? null) == $wh->id ? 'selected' : '' }}>
                                    {{ $wh->name }} ({{ $wh->type === 'display' ? 'Etalase' : 'Gudang' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="mb-3">
                        <label class="form-label">Jumlah <span class="text-danger">*</span></label>
                        <input type="number" name="quantity" id="mutate_quantity" class="form-control" min="1" value="1" required>
                    </div>
                    <div class="mb-0">
                        <label class="form-label" id="mutate_reason_label">Alasan / Keterangan</label>
                        <textarea name="reason" id="mutate_reason" class="form-control" rows="2" maxlength="500" placeholder="{{ $meta['out_placeholder'] }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary" id="btnSubmitMutate" data-submit-protect="true">Simpan Mutasi</button>
                </div>
            </form>
        </div>
    </div>
@endsection
@section('script')
<script>
    (function() {
        const reasonRequiredOnOut = @json($meta['reason_required_on_out']);
        const outPlaceholder = @json($meta['out_placeholder']);

        const mutateModal = new bootstrap.Modal(document.getElementById('mutateOpsItemModal'));
        const editModalEl = document.getElementById('editOpsItemModal');
        const editModal = editModalEl ? new bootstrap.Modal(editModalEl) : null;

        const mutateForm = document.getElementById('mutateOpsItemForm');
        const mutateType = document.getElementById('mutate_type');
        const mutateQty = document.getElementById('mutate_quantity');
        const mutateReason = document.getElementById('mutate_reason');
        const mutateReasonLabel = document.getElementById('mutate_reason_label');
        const btnSubmitMutate = document.getElementById('btnSubmitMutate');

        let activeStock = 0;

        function syncMutateFields() {
            const isOut = mutateType.value === 'out';
            const needReason = isOut && reasonRequiredOnOut;
            mutateReason.required = needReason;
            mutateReasonLabel.innerHTML = needReason
                ? 'Alasan / Keterangan <span class="text-danger">*</span>'
                : 'Alasan / Keterangan <span class="text-muted fs-11">(Opsional)</span>';
            mutateReason.placeholder = isOut ? outPlaceholder : 'Keterangan penambahan (opsional)';
            if (isOut && activeStock > 0) {
                mutateQty.max = activeStock;
            } else {
                mutateQty.removeAttribute('max');
            }
            btnSubmitMutate.className = isOut ? 'btn btn-danger' : 'btn btn-success';
            btnSubmitMutate.textContent = isOut ? 'Simpan Pengurangan' : 'Simpan Penambahan';
        }

        mutateType.addEventListener('change', syncMutateFields);

        document.querySelectorAll('.btn-open-mutate').forEach(btn => {
            btn.addEventListener('click', () => {
                activeStock = Number(btn.dataset.stock || 0);
                mutateForm.action = btn.dataset.action;
                document.getElementById('mutate_item_name').textContent = btn.dataset.name;
                document.getElementById('mutate_item_stock').textContent = activeStock;
                document.getElementById('mutate_item_unit').textContent = btn.dataset.unit || 'pcs';
                mutateType.value = btn.dataset.type || 'out';
                mutateQty.value = 1;
                mutateReason.value = '';
                syncMutateFields();
                mutateModal.show();
            });
        });

        document.querySelectorAll('.btn-open-edit').forEach(btn => {
            btn.addEventListener('click', () => {
                if (!editModal) return;
                document.getElementById('editOpsItemForm').action = btn.dataset.action;
                document.getElementById('edit_ops_name').value = btn.dataset.name;
                document.getElementById('edit_ops_unit').value = btn.dataset.unit || 'pcs';
                document.getElementById('edit_ops_min_stock').value = btn.dataset.minStock || 0;
                document.getElementById('edit_ops_purchase_price').value = btn.dataset.purchasePrice || 0;
                editModal.show();
            });
        });
    })();
</script>
@endsection
