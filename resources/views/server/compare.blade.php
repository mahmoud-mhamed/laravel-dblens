@extends('dblens::layout')

@php $tones = ['added' => ['+', 'text-emerald-700'], 'removed' => ['−', 'text-red-700'], 'changed' => ['~', 'text-amber-700']]; @endphp

@section('content')
<div class="space-y-4">
    <section class="bg-white rounded shadow-sm border border-slate-200">
        <div class="px-4 py-3 border-b">
            <h1 class="font-semibold">Compare structure</h1>
            <p class="text-xs text-slate-500 mt-1">Shows what <span class="mono">{{ $connection }}</span> needs to match another connection. Nothing is changed.</p>
        </div>
        <form method="GET" class="px-4 py-3 flex items-center gap-2 text-sm">
            @if ($others === [])
                <span class="text-slate-500">There is no other connection of the same kind to compare with.</span>
            @else
                <label for="with">Compare with</label>
                <select id="with" name="with" class="px-2 py-1.5 border border-slate-300 rounded mono">
                    @foreach ($others as $o) <option value="{{ $o }}" @selected($o === $with)>{{ $o }}</option> @endforeach
                </select>
                <button class="px-3 py-1.5 bg-sky-600 text-white rounded hover:bg-sky-700">Compare</button>
            @endif
        </form>
        <p class="px-4 pb-3 text-xs text-slate-500">
            To check it against your migrations, run <code class="mono bg-slate-100 px-1 rounded">php artisan dblens:diff {{ $connection }}</code>.
            It goes through the migrations' own code, so it only works from the console.
        </p>
    </section>

    @if ($error)
        <p class="bg-red-50 border border-red-200 text-red-800 rounded p-3 text-sm">{{ $error }}</p>
    @elseif ($with && $lines === [])
        <p class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded p-3 text-sm">Both have the same structure.</p>
    @elseif ($with)
        <section class="bg-white rounded shadow-sm border border-slate-200">
            <h2 class="px-4 py-3 border-b font-semibold">{{ count($lines) }} difference(s)</h2>
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <tbody>
                    {{-- Not $table: the layout takes that for the page's table. --}}
                    @foreach ($lines as [$kind, $changed, $what])
                        <tr class="border-t">
                            <td class="px-4 py-1.5 mono font-bold w-8 {{ $tones[$kind][1] }}" title="{{ $kind }}">{{ $tones[$kind][0] }}</td>
                            <td class="px-2 py-1.5 mono whitespace-nowrap">{{ $changed }}</td>
                            <td class="px-4 py-1.5 mono text-xs">{{ $what }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </section>
        <section class="bg-white rounded shadow-sm border border-slate-200" x-data="{ copied: false }">
            <div class="px-4 py-3 border-b flex items-center justify-between">
                <h2 class="font-semibold">Migration for <span class="mono">{{ $connection }}</span></h2>
                <button type="button" class="text-xs px-3 py-1 bg-slate-100 rounded hover:bg-slate-200"
                        @click="navigator.clipboard.writeText($refs.code.textContent).then(() => { copied = true; setTimeout(() => copied = false, 1500); })"
                        x-text="copied ? 'Copied' : 'Copy'"></button>
            </div>
            <p class="px-4 pt-3 text-xs text-slate-500">Review it first. Whatever would remove something is commented out: a rename looks like a removal and an addition.</p>
            <pre x-ref="code" class="px-4 py-3 text-xs mono overflow-x-auto">{{ $migration }}</pre>
        </section>
    @endif
</div>
@endsection
