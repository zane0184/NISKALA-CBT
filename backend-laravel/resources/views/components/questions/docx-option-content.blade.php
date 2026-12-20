@props(['content' => ''])

@php
    $content = trim((string) $content);
    $segments = preg_split('/\\s+\\|\\s+/u', $content) ?: [];
    $columns = [];
    if (count($segments) === 2) {
        foreach ($segments as $segment) {
            $parts = explode(':', $segment, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                $columns = [];
                break;
            }
            $columns[] = ['heading' => trim($parts[0]), 'value' => trim($parts[1])];
        }
    }
@endphp

@if(count($columns) === 2)
    <div class="my-2 w-full overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="w-full min-w-[18rem] border-collapse text-left text-sm">
            <thead>
                <tr class="bg-slate-100 text-slate-700">
                    @foreach($columns as $column)
                        <th scope="col" class="border-b border-slate-200 px-3 py-2 font-bold">{{ $column['heading'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                <tr class="text-slate-800">
                    @foreach($columns as $column)
                        <td class="border-r border-slate-100 px-3 py-2 align-top last:border-r-0">{{ $column['value'] }}</td>
                    @endforeach
                </tr>
            </tbody>
        </table>
    </div>
@else
    <span>{{ $content }}</span>
@endif
