@props(['route', 'placeholder' => 'Cari...', 'statuses' => [], 'operator' => false])
@php
    $sorts = ['periode' => 'Periode', 'komoditas' => 'Komoditas', 'status' => 'Status', 'created_at' => 'Tanggal input'];
    if ($operator) $sorts['operator'] = 'Operator';
    $sel = 'px-3 py-2 rounded-lg border border-blue-100 bg-white text-sm text-slate-700';
    $aktif = request()->hasAny(['search', 'status', 'komoditas_id', 'periode', 'sort', 'dir']);
@endphp
<form method="GET" {{ $attributes->merge(['class' => 'p-4 border-b border-blue-50 flex items-center gap-3 flex-wrap']) }}>
    <div class="flex items-center gap-2 flex-1 min-w-[220px] px-3 py-2 rounded-lg border border-blue-100 bg-blue-50/30">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ $placeholder }}"
               class="flex-1 text-sm bg-transparent outline-none text-slate-700 placeholder-slate-400">
    </div>
    @if ($statuses)
        <select name="status" class="{{ $sel }}" onchange="this.form.requestSubmit()">
            <option value="">Semua status</option>
            @foreach ($statuses as $v => $l)
                <option value="{{ $v }}" @selected(request('status') === $v)>{{ $l }}</option>
            @endforeach
        </select>
    @endif
    <select name="komoditas_id" class="{{ $sel }}" onchange="this.form.requestSubmit()">
        <option value="">Semua komoditas</option>
        @foreach (\App\Models\Komoditas::orderBy('nama')->get(['id', 'nama']) as $k)
            <option value="{{ $k->id }}" @selected((string) request('komoditas_id') === (string) $k->id)>{{ $k->nama }}</option>
        @endforeach
    </select>
    <input type="month" name="periode" value="{{ request('periode') }}" class="{{ $sel }}" onchange="this.form.requestSubmit()">
    <select name="sort" class="{{ $sel }}" onchange="this.form.requestSubmit()" aria-label="Urutkan">
        @foreach ($sorts as $v => $l)
            <option value="{{ $v }}" @selected(request('sort', 'created_at') === $v)>{{ $l }}</option>
        @endforeach
    </select>
    <select name="dir" class="{{ $sel }}" onchange="this.form.requestSubmit()" aria-label="Arah urutan">
        <option value="desc" @selected(request('dir', request('sort', 'created_at') === 'created_at' ? 'desc' : 'asc') === 'desc')>Z → A / terbaru dulu</option>
        <option value="asc" @selected(request('dir', request('sort', 'created_at') === 'created_at' ? 'desc' : 'asc') === 'asc')>A → Z / terlama dulu</option>
    </select>
    <button type="submit" class="px-4 py-2 rounded-lg text-sm font-medium border border-blue-200 text-blue-600 hover:bg-blue-100 transition-colors">Terapkan</button>
    @if ($aktif)
        <a href="{{ $route }}" class="text-xs text-slate-400 hover:text-slate-600">Reset</a>
    @endif
</form>
