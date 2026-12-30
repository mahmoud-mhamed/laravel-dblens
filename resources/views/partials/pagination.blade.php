{{-- Own markup, not Laravel's default view: that one uses classes the bundled CSS doesn't have, and the host app may have replaced it. --}}
@if ($paginator->hasPages())
    @php
        $item = 'relative inline-flex items-center px-4 py-2 -ml-px text-sm font-medium bg-white border border-slate-300 leading-5';
        $link = 'text-slate-700 hover:text-slate-500 focus:z-10 focus:outline-none focus:border-sky-400';
    @endphp
    <nav aria-label="Pagination" class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-sm text-slate-700">
            Showing <span class="font-medium">{{ $paginator->firstItem() ?? 0 }}</span>
            to <span class="font-medium">{{ $paginator->lastItem() ?? 0 }}</span>
            of <span class="font-medium">{{ $paginator->total() }}</span> results
        </p>
        <span class="inline-flex shadow-sm rounded">
            @if ($paginator->onFirstPage())
                <span aria-disabled="true" class="{{ $item }} rounded-l text-slate-400 cursor-default">‹</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="Previous page" class="{{ $item }} {{ $link }} rounded-l">‹</a>
            @endif
            @foreach ($elements as $element)
                @if (is_string($element))
                    <span aria-disabled="true" class="{{ $item }} text-slate-400 cursor-default">{{ $element }}</span>
                @else
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span aria-current="page" class="{{ str_replace('bg-white', 'bg-sky-50', $item) }} text-sky-700 cursor-default">{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" aria-label="Page {{ $page }}" class="{{ $item }} {{ $link }}">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="Next page" class="{{ $item }} {{ $link }} rounded-r">›</a>
            @else
                <span aria-disabled="true" class="{{ $item }} rounded-r text-slate-400 cursor-default">›</span>
            @endif
        </span>
    </nav>
@endif
