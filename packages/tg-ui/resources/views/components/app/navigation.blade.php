@props(['links', 'label'])
<nav class="app-navigation" aria-label="{{ $label }}">
    @foreach($links as $link)
        <a href="{{ $link['href'] }}" @if($link['current'] ?? false) aria-current="page" @endif>{{ $link['label'] }}</a>
    @endforeach
</nav>
