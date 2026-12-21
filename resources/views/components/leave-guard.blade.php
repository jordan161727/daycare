{{-- Asks before leaving a page with unsaved changes, iPhone and iPad included: see resources/js/leave-guard.js. --}}
@once
<script>{!! preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', file_get_contents(resource_path('js/leave-guard.js'))) !!}</script>
@endonce
