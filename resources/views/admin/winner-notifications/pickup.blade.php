<x-tg-ui::print.layout :title="$draw->event_name.' pickup sheet'" document-title="Giveaway pickup sheet">
    <div class="print-screen-only">
        <a href="{{ route('admin.draws.status', [$event, $draw]) }}">Back to draw results</a>
    </div>
    <x-tg-ui::print.header :values="['Event' => $draw->event_name, 'Draw' => ucfirst($draw->kind), 'Draw time (UTC)' => $draw->drawn_at->format('Y-m-d H:i:s')]" notes="" />
    <table class="print-material" style="overflow-wrap:anywhere">
        <colgroup><col style="width:19%"><col style="width:19%"><col style="width:37%"><col style="width:25%"></colgroup>
        <thead><tr><th scope="col">Last name</th><th scope="col">First name</th><th scope="col">Email</th><th scope="col">Notes</th></tr></thead>
        <tbody>
        @foreach ($winners as $winner)
            <tr><td>{{ $winner->last_name }}</td><td>{{ $winner->first_name }}</td><td>{{ $winner->email }}</td><td style="height:2em"></td></tr>
        @endforeach
        </tbody>
    </table>
</x-tg-ui::print.layout>
