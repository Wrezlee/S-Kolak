@props(['col', 'label'])
@php
    $sort = request('sort', 'created_at');
    $dir  = request('dir', $sort === 'created_at' ? 'desc' : 'asc');
    $aktif = $sort === $col;
    $url = request()->fullUrlWithQuery(['sort' => $col, 'dir' => $aktif && $dir === 'asc' ? 'desc' : 'asc', 'page' => null]);
@endphp
<th class="px-4 py-3 text-left font-semibold text-slate-600 whitespace-nowrap">
    <a href="{{ $url }}" class="hover:text-blue-600">{{ $label }}@if ($aktif) {{ $dir === 'asc' ? '▲' : '▼' }}@endif</a>
</th>
