<?php
/**
 * File Browser Template
 *
 * @var array       $project
 * @var array       $files
 * @var string      $currentPath
 * @var array       $breadcrumbs
 * @var string|null $parentPath
 * @var string      $searchQuery
 * @var array       $storageUsage
 * @var string      $userRole
 * @var int         $trashCount
 */
$isEditorOrOwner = in_array($userRole, ['editor', 'owner'], true);
$searchQuery = $searchQuery ?? '';
$pid = (int)$project['id'];
$uploadLimit = effectiveUploadLimit();
?>

<?php projectNav($project, $userRole, 'files', $storageUsage); ?>

<?php if (!empty($openConflicts)): ?>
    <div class="conflict-banner" role="alert">
        <strong>Unresolved conflict<?= count($openConflicts) === 1 ? '' : 's' ?>:</strong>
        <?php foreach ($openConflicts as $oc): ?>
            <a href="/projects/<?= (int)$project['id'] ?>/conflicts/<?= (int)$oc['id'] ?>"><?= e(($oc['folder_path'] !== '' ? $oc['folder_path'] . '/' : '') . $oc['filename']) ?></a>
        <?php endforeach; ?>
        <span class="text-muted small">- your upload is waiting. Open it to decide what to keep.</span>
    </div>
<?php endif; ?>

<!-- Search Bar -->
<form method="get" action="/projects/<?= $pid ?>/files" class="mb-3" role="search">
    <div class="input-group input-group-sm">
        <label for="file-search" class="sr-only">Search files and folders</label>
        <input type="search" id="file-search" name="q" class="form-control" placeholder="Search files and folders in this project..."
               value="<?= e($searchQuery) ?>">
        <div class="input-group-append">
            <button type="submit" class="btn btn-outline-secondary">Search</button>
            <?php if ($searchQuery !== ''): ?>
                <a href="/projects/<?= $pid ?>/files" class="btn btn-outline-secondary">Clear</a>
            <?php endif; ?>
        </div>
    </div>
</form>

<!-- Breadcrumb and Action Toolbar -->
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap">
    <?php if ($searchQuery !== ''): ?>
        <div class="text-muted small">
            Search results for <strong>"<?= e($searchQuery) ?>"</strong>
            <?php if (count($files) >= 200): ?>(showing the first 200 - refine your search)<?php endif; ?>
        </div>
    <?php else: ?>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-0">
                <li class="breadcrumb-item">
                    <a href="/projects/<?= $pid ?>/files">root</a>
                </li>
                <?php foreach ($breadcrumbs as $index => $crumb): ?>
                    <?php if ($index === count($breadcrumbs) - 1): ?>
                        <li class="breadcrumb-item active" aria-current="page"><?= e($crumb['name']) ?></li>
                    <?php else: ?>
                        <li class="breadcrumb-item">
                            <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($crumb['path']) ?>"><?= e($crumb['name']) ?></a>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>

    <div class="btn-group my-1 toolbar-actions" role="group" aria-label="File actions">
        <?php if ($isEditorOrOwner && $searchQuery === ''): ?>
            <button type="button" class="btn btn-sm btn-outline-primary" data-toggle="modal" data-target="#uploadModal">
                Upload
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-toggle="modal" data-target="#folderModal">
                New Folder
            </button>
        <?php endif; ?>
        <a href="/projects/<?= $pid ?>/download-zip<?= $currentPath !== '' && $searchQuery === '' ? '?path=' . urlencode($currentPath) : '' ?>"
           class="btn btn-sm btn-outline-dark">
            <?= $currentPath !== '' && $searchQuery === '' ? 'Download folder (ZIP)' : 'Download ZIP' ?>
        </a>
        <?php if ($isEditorOrOwner && $trashCount > 0): ?>
            <a href="/projects/<?= $pid ?>/trash" class="btn btn-sm btn-outline-secondary">Trash (<?= (int)$trashCount ?>)</a>
        <?php endif; ?>
    </div>
</div>

<!-- File Listing -->
<div class="file-browser js-drop-upload" <?= $isEditorOrOwner && $searchQuery === '' ? 'data-upload-modal="#uploadModal"' : '' ?>>
    <div class="file-browser-header">
        <span class="font-weight-bold">Name</span>
        <span class="text-muted small">
            <?php $shownTotal = $totalItems !== null ? (int)$totalItems : count($files); ?>
            <?= !empty($searchTruncated) ? 'First ' : '' ?><?= $shownTotal ?> item<?= $shownTotal === 1 ? '' : 's' ?><?php if ($pageCount > 1): ?>, page <?= (int)$page ?> of <?= (int)$pageCount ?><?php endif; ?>
        </span>
    </div>

    <?php if ($parentPath !== null && $searchQuery === ''): ?>
        <div class="file-row">
            <div class="file-name">
                <a href="/projects/<?= $pid ?>/files<?= $parentPath !== '' ? '?path=' . urlencode($parentPath) : '' ?>">
                    .. <span class="text-muted small">(Parent Folder)</span>
                </a>
            </div>
            <div class="file-meta">&nbsp;</div>
            <div class="file-actions"></div>
        </div>
    <?php endif; ?>

    <?php if (!empty($searchTruncated)): ?>
        <div class="search-limit-note" role="status">
            Showing the first <?= (int)\App\Models\File::SEARCH_LIMIT ?> matches for "<?= e($searchQuery) ?>"; there are more.
            Use a longer search term to narrow it down.
        </div>
    <?php endif; ?>

    <?php if ($searchQuery !== '' && empty($files)): ?>
        <div class="p-4 text-center text-muted">
            No files or folders matched "<?= e($searchQuery) ?>".
        </div>
    <?php elseif (empty($files) && $parentPath === null): ?>
        <div class="empty-state">
            <h5>This project is empty</h5>
            <p class="text-muted">Upload files or a whole folder, or create folders to organise your work.</p>
            <?php if ($isEditorOrOwner): ?>
                <button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#uploadModal">
                    Upload your first files
                </button>
            <?php endif; ?>
        </div>
    <?php elseif (empty($files) && $parentPath !== null): ?>
        <div class="p-4 text-center text-muted">
            This folder is empty.<?php if ($isEditorOrOwner): ?> Drop files here or use Upload.<?php endif; ?>
        </div>
    <?php else: ?>
        <?php foreach ($files as $item): ?>
            <div class="file-row">
                <?php if ($item['is_folder']): ?>
                    <?php $folderTargetPath = ($item['folder_path'] !== '' ? $item['folder_path'] . '/' : '') . $item['filename']; ?>
                    <div class="file-name">
                        <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($folderTargetPath) ?>">
                            <?= e($item['filename']) ?>/
                        </a>
                        <?php if ($searchQuery !== '' && $item['folder_path'] !== ''): ?>
                            <span class="text-muted small ml-1">in
                                <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($item['folder_path']) ?>"><?= e($item['folder_path']) ?></a></span>
                        <?php endif; ?>
                    </div>
                    <div class="file-meta">Folder</div>
                    <div class="file-actions btn-group">
                        <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($folderTargetPath) ?>"
                           class="btn btn-outline-secondary btn-sm-action" aria-label="Open folder <?= e($item['filename']) ?>">
                            Open
                        </a>
                        <?php if ($isEditorOrOwner): ?>
                            <button type="button"
                                    class="btn btn-outline-secondary btn-sm-action btn-rename"
                                    data-action="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/rename"
                                    data-name="<?= e($item['filename']) ?>"
                                    aria-label="Rename folder <?= e($item['filename']) ?>">
                                Rename
                            </button>
                            <form method="post" action="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/delete" class="d-inline">
                                <?= \App\Core\CSRF::field() ?>
                                <button type="submit" class="btn btn-outline-danger btn-sm-action"
                                        aria-label="Move folder <?= e($item['filename']) ?> to Trash"
                                        data-confirm="Move folder '<?= e($item['filename']) ?>' and everything inside it to Trash? You can restore it later.">
                                    Delete
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="file-name">
                        <a href="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/preview">
                            <?= e($item['filename']) ?>
                        </a>
                        <?php if ($searchQuery !== '' && $item['folder_path'] !== ''): ?>
                            <span class="text-muted small ml-1">in
                                <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($item['folder_path']) ?>"><?= e($item['folder_path']) ?></a></span>
                        <?php endif; ?>
                    </div>
                    <div class="file-meta">
                        <?php if (!empty($item['version_number'])): ?>v<?= (int)$item['version_number'] ?> &bull; <?php endif; ?>
                        <?= formatFileSize((int)($item['file_size'] ?? 0)) ?> &bull;
                        <span title="<?= e(formatDate($item['updated_at'] ?? $item['created_at'])) ?>"><?= timeAgo($item['updated_at'] ?? $item['created_at']) ?></span>
                        <?php if (!empty($item['uploader_name'])): ?>by <?= e($item['uploader_name']) ?><?php endif; ?>
                    </div>
                    <div class="file-actions btn-group">
                        <a href="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/preview"
                           class="btn btn-outline-secondary btn-sm-action" aria-label="Preview <?= e($item['filename']) ?>">
                            Preview
                        </a>
                        <a href="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/download"
                           class="btn btn-outline-secondary btn-sm-action" aria-label="Download <?= e($item['filename']) ?>">
                            Download
                        </a>
                        <a href="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/history"
                           class="btn btn-outline-secondary btn-sm-action" aria-label="Version history of <?= e($item['filename']) ?>">
                            History
                        </a>
                        <?php if ($isEditorOrOwner): ?>
                            <button type="button"
                                    class="btn btn-outline-secondary btn-sm-action btn-rename"
                                    data-action="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/rename"
                                    data-name="<?= e($item['filename']) ?>"
                                    aria-label="Rename <?= e($item['filename']) ?>">
                                Rename
                            </button>
                            <form method="post" action="/projects/<?= $pid ?>/files/<?= e($item['id']) ?>/delete" class="d-inline">
                                <?= \App\Core\CSRF::field() ?>
                                <button type="submit" class="btn btn-outline-danger btn-sm-action"
                                        aria-label="Move <?= e($item['filename']) ?> to Trash"
                                        data-confirm="Move '<?= e($item['filename']) ?>' to Trash? Its history is kept and you can restore it later.">
                                    Delete
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($pageCount > 1): ?>
        <?php $pageUrl = function ($n) use ($pid, $currentPath) {
            $q = [];
            if ($currentPath !== '') { $q['path'] = $currentPath; }
            if ($n > 1) { $q['page'] = $n; }
            return '/projects/' . $pid . '/files' . ($q ? '?' . http_build_query($q) : '');
        }; ?>
        <nav class="file-pager" aria-label="Pages of this folder">
            <?php if ($page > 1): ?><a href="<?= e($pageUrl($page - 1)) ?>" rel="prev">Previous</a><?php endif; ?>
            <span>Page <?= (int)$page ?> of <?= (int)$pageCount ?></span>
            <?php if ($page < $pageCount): ?><a href="<?= e($pageUrl($page + 1)) ?>" rel="next">Next</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>

<!-- Modals for Editors/Owners -->
<?php if ($isEditorOrOwner): ?>
<div class="modal fade" id="uploadModal" tabindex="-1" role="dialog" aria-labelledby="uploadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <!-- Works as a normal form without JavaScript; app.js upgrades it to batched AJAX with progress -->
        <form method="post" action="/projects/<?= $pid ?>/files/upload" enctype="multipart/form-data"
              class="js-upload-form" data-mode="upload" novalidate
              data-max-bytes="<?= e((string)$uploadLimit) ?>"
              data-max-files="<?= e((string)maxFilesPerUpload()) ?>"
              data-max-request-bytes="<?= e((string)postMaxBytes()) ?>">
            <?= \App\Core\CSRF::field() ?>
            <input type="hidden" name="folder_path" value="<?= e($currentPath) ?>">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="uploadModalLabel">Upload to <code>root<?= $currentPath !== '' ? '/' . e($currentPath) : '' ?></code></h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="upload-zone mb-2">
                        <!-- The label opens the file dialog natively: no JavaScript click forwarding -->
                        <label for="uploadFiles" class="upload-label mb-1">Click to choose files, or drop them here</label>
                        <input type="file" id="uploadFiles" name="files[]" multiple class="upload-input file-input-hidden">
                        <div class="text-muted small">
                            Up to <?= formatFileSize($uploadLimit) ?> per file. A file with an existing name becomes a new version.
                        </div>
                    </div>

                    <div class="text-center mb-3 js-folder-picker d-none">
                        <label for="uploadFolder" class="btn btn-sm btn-outline-secondary mb-0">Choose a folder...</label>
                        <input type="file" id="uploadFolder" class="upload-folder-input file-input-hidden" webkitdirectory directory multiple>
                        <span class="text-muted small ml-1">Keeps the folder structure</span>
                    </div>

                    <ul class="upload-file-list list-unstyled small mb-3" aria-live="polite"></ul>

                    <div class="form-group mb-2">
                        <label for="uploadNote" class="small font-weight-bold">What changed? <span class="font-weight-normal text-muted">(optional, saved with each version)</span></label>
                        <input type="text" id="uploadNote" name="note" class="form-control form-control-sm" maxlength="500"
                               placeholder="e.g. Fixed login validation">
                    </div>

                    <div class="progress upload-progress d-none mb-2" style="height: 1.25rem;">
                        <div class="progress-bar" role="progressbar" style="width: 0%;" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">0%</div>
                    </div>
                    <div class="upload-feedback" aria-live="assertive"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary js-upload-cancel" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary js-upload-submit">Upload</button>
                    <button type="button" class="btn btn-primary js-upload-done d-none">Done</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- New Folder Modal -->
<div class="modal fade" id="folderModal" tabindex="-1" role="dialog" aria-labelledby="folderModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" action="/projects/<?= $pid ?>/files/create-folder">
            <?= \App\Core\CSRF::field() ?>
            <input type="hidden" name="parent_path" value="<?= e($currentPath) ?>">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="folderModalLabel">Create New Folder</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label for="folder_name">Folder Name</label>
                        <input type="text" class="form-control js-autofocus" id="folder_name" name="folder_name"
                               required maxlength="100" placeholder="e.g. assets, src, docs">
                        <small class="form-text text-muted">Letters, numbers, spaces, dots, hyphens and underscores. Other characters become "_".</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create Folder</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Rename Modal -->
<div class="modal fade" id="renameModal" tabindex="-1" role="dialog" aria-labelledby="renameModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" action="" id="renameForm">
            <?= \App\Core\CSRF::field() ?>

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="renameModalLabel">Rename Item</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label for="rename_new_name">New Name</label>
                        <input type="text" class="form-control js-autofocus" id="rename_new_name" name="new_name" required maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Name</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
