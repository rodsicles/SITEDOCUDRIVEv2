@if(!empty($explorerLevels))
<nav class="doc-folders" aria-label="Folders in this location">
    @foreach($explorerLevels as $level)
        <section class="doc-folders__level">
            <h3 class="doc-folders__label">{{ $level['heading'] ?: 'Folders' }}</h3>
            <div class="doc-folders__grid">
                @forelse($level['folders'] as $folder)
                    @php
                        $isSelected = (int) ($level['selected_id'] ?? 0) === (int) $folder->folder_id;
                        $folderCount = (int) ($folder->documents_count ?? 0);
                    @endphp
                    <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $folder->folder_id]) }}"
                       class="doc-folder-tile {{ $isSelected ? 'is-selected' : '' }}"
                       title="{{ $folder->folder_name }}"
                       @if($isSelected) aria-current="page" @endif>
                        <i class="{{ $folder->is_private ? 'fas fa-lock' : 'far fa-folder' }} doc-folder-tile__icon" aria-hidden="true"></i>
                        <span class="doc-folder-tile__text">
                            <span class="doc-folder-tile__name">{{ $folder->folder_name }}</span>
                            <span class="doc-folder-tile__count">{{ $folderCount }} {{ $folderCount === 1 ? 'file' : 'files' }}</span>
                        </span>
                    </a>
                @empty
                    <p class="ui-empty__text">No folders at this level.</p>
                @endforelse
            </div>
        </section>
    @endforeach
</nav>
@endif
