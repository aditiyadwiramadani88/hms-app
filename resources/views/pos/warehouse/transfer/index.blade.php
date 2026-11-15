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
                <div class="card-header">
                    <h5 class="card-title mb-0">Pindahkan Stok</h5>
                </div>
                <div class="card-body">
                    <form action="{{ route('warehouse.transfer.store') }}" method="POST">
                        @csrf
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label">Dari Gudang (Cabang Ini)</label>
                                <select name="from_warehouse_id" class="form-select" required>
                                    <option value="">-- Pilih --</option>
                                    @foreach($sourceWarehouses as $wh)
                                        <option value="{{ $wh->id }}">{{ $wh->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Ke Gudang (Bisa Lintas Cabang)</label>
                                <select name="to_warehouse_id" class="form-select" required>
                                    <option value="">-- Pilih --</option>
                                    @foreach($allWarehouses as $wh)
                                        <option value="{{ $wh->id }}">{{ $wh->name }} ({{ $wh->hotel->name ?? 'Unknown Hotel' }})</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="border rounded p-3 bg-light mb-3">
                            <h6 class="mb-3"><i class="ri-shopping-cart-2-line me-1 text-primary"></i> Pilih Barang, Jumlah & Keterangan</h6>
                            <div class="row g-3">
                                <div class="col-md-5">
                                    <label class="form-label">Barang <span class="text-danger">*</span></label>
                                    <select name="items[0][inventory_id]" class="form-select" required>
                                        <option value="">-- Pilih Barang --</option>
                                        @foreach($inventories as $inv)
                                            <option value="{{ $inv->id }}">{{ $inv->name }} (Stok Total: {{ $inv->stock }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Jumlah Pindah <span class="text-danger">*</span></label>
                                    <input type="number" name="items[0][quantity]" class="form-control" required min="1" value="1">
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label">Keterangan / Keperluan Pengambilan</label>
                                    <input type="text" name="notes" class="form-control" placeholder="Contoh: Restock etalase shift siang, ambil sprei, dll.">
                                </div>
                            </div>
                            <div class="d-flex align-items-center mt-2 text-muted small">
                                <i class="ri-user-follow-line text-info me-1"></i>
                                <span>Mutasi ini akan dicatat otomatis atas nama akun: <strong class="text-dark">{{ auth()->user()->name ?? 'User' }}</strong></span>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary" data-submit-protect="true">Lakukan Mutasi</button>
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
                                    <th>Items</th>
                                    <th>Petugas (Akun)</th>
                                    <th>Keterangan</th>
                                    <th>Status</th>
                                    <th>Tanggal & Jam</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($transfers as $tr)
                                <tr>
                                    <td><code>{{ $tr->transfer_number }}</code></td>
                                    <td><span class="badge bg-light text-dark border">{{ $tr->fromWarehouse->name ?? '-' }}</span></td>
                                    <td><span class="badge bg-light text-dark border">{{ $tr->toWarehouse->name ?? '-' }}</span></td>
                                    <td>
                                        @if($tr->items->count() > 0)
                                            <button class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#trItems{{ $tr->id }}">
                                                {{ $tr->items->count() }} item <i class="ri-arrow-down-s-line"></i>
                                            </button>
                                        @else
                                            <span class="text-muted">-</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="avatar-xs me-2">
                                                <span class="avatar-title rounded-circle bg-primary-subtle text-primary fw-semibold fs-12">
                                                    {{ strtoupper(substr($tr->creator->name ?? 'U', 0, 1)) }}
                                                </span>
                                            </div>
                                            <div>
                                                <h6 class="fs-13 mb-0">{{ $tr->creator->name ?? 'System' }}</h6>
                                                <small class="text-muted">{{ $tr->creator?->roles?->first()?->name ?? 'Staff' }}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        @if($tr->notes)
                                            <span class="text-body">{{ $tr->notes }}</span>
                                        @else
                                            <span class="text-muted fst-italic">-</span>
                                        @endif
                                    </td>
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
                                    <td>
                                        <div>{{ $tr->transfer_date ? $tr->transfer_date->format('d M Y') : $tr->created_at->format('d M Y') }}</div>
                                        <small class="text-muted">{{ $tr->created_at->format('H:i') }} WIB</small>
                                    </td>
                                </tr>
                                @if($tr->items->count() > 0)
                                <tr class="collapse" id="trItems{{ $tr->id }}">
                                    <td colspan="8" class="p-0">
                                        <div class="bg-light-subtle p-3 ps-4 border-start border-3 border-primary">
                                            <div class="fw-semibold text-muted fs-12 mb-1">Rincian Barang Dimutasi:</div>
                                            @foreach($tr->items as $item)
                                            <div class="text-dark fs-13 py-1">
                                                <i class="ri-checkbox-blank-circle-fill text-primary fs-9 me-2"></i>
                                                <strong>{{ $item->inventory->name ?? 'Item #'.$item->inventory_id }}</strong>: <span class="badge bg-info-subtle text-info">{{ $item->quantity }} pcs</span>
                                            </div>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                                @endif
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
