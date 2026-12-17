{{-- Top bar: "Refresh website" — rebuilds every page of the live site (and sitemap.xml) with the latest content. --}}
<form method="POST" action="{{ route('admin.refresh-website') }}" class="me-2">
    @csrf
    <x-filament::button type="submit" size="sm" color="gray" icon="heroicon-o-arrow-path" tooltip="Clear the website’s cache so every page and the sitemap show the latest content">
        Refresh website
    </x-filament::button>
</form>
