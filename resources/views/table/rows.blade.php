@php
    // Kept to the bare minimum per cell: the editor, the row preview and the
    // buttons' behaviour exist once, in table/cell-editor.blade.php.
    $rowBase = route('dblens.table.browse', ['connection' => $connection, 'table' => $table]) . '/r/';
    $hasDeletedAt = in_array('deleted_at', $columnNames, true);
    $fkBase = array_map(fn ($fk) => route('dblens.table.browse', ['connection' => $connection, 'table' => $fk['foreign_table']]) . '/r/', $foreign_keys);
    // Row keys are encoded twice in a URL. Once isn't enough for a key with a slash,
    // and route() encodes differently from one Laravel version to the next.
@endphp
<tbody class="dbl-rows" id="dblens-rows">
@forelse ($rows as $i => $row)
@php $rk = $rowKey($row); $deleted = $hasDeletedAt && $row['deleted_at'] !== null; @endphp
<tr @if ($rk !== null) data-k="{{ $rk }}" @else data-i="{{ $i }}" @endif @if ($deleted) data-d title="Soft-deleted at {{ $row['deleted_at'] }}" @endif>
@if ($hasPk && ! $readOnly)
<td>@if ($rk)<input type="checkbox" name="keys[]" value="{{ $rk }}" aria-label="Select row">@endif</td>
@endif
<td class="act"><button type="button" data-a="preview" title="Preview row">👁</button>@if ($rk)<a class="open" href="{{ $rowBase . rawurlencode($rk) }}" title="Open row page">↗</a><button type="button" data-a="copy" title="Copy row (JSON / INSERT)">📋</button>@unless ($readOnly)<a class="edit" href="{{ $rowBase . rawurlencode($rk) }}/edit" title="Edit row">✎</a><button type="button" class="add" data-a="duplicate" title="Duplicate row">⧉</button>@if ($hasDeletedAt)<button type="button" class="add" data-a="restore" title="Restore row (clear deleted_at)" @unless ($deleted) hidden @endunless>↩</button>@endif<button type="button" class="del" data-a="delete" title="Delete row">🗑</button>@endunless @endif</td>
@foreach ($columnNames as $name)
@php
    $val = $row[$name] ?? null;
    $fk = $foreign_keys[$name] ?? null;
    $editable = ! $readOnly && $rk !== null && ! in_array($name, $primary_key, true);
    if (is_resource($val)) $val = '(binary)';
    if (is_bool($val)) $val = (int) $val;
    $text = $val === null ? null : \Illuminate\Support\Str::limit((string) $val, $truncate);
@endphp
<td class="v{{ $editable ? ' e' : '' }}">@if ($text === null)<i>NULL</i>@elseif ($fk && $val !== '' && $val !== \MahmoudMhamed\DbLens\Support\MaskedColumns::TEXT)<a href="{{ $fkBase[$name] . rawurlencode(rawurlencode(json_encode([$fk['foreign_column'] => $val]))) }}">{{ $text }}</a>@else{{ $text }}@endif</td>
@endforeach
</tr>
@empty
<tr><td colspan="{{ count($columns) + ($hasPk && ! $readOnly ? 2 : 1) }}" class="px-3 py-6 text-center text-slate-400">No rows.</td></tr>
@endforelse
</tbody>
