<?php
/**
 * File Preview Template
 *
 * @var array       $project
 * @var array       $file
 * @var array       $version
 * @var bool        $isText
 * @var bool        $isImage
 * @var string|null $content
 * @var bool        $truncated
 * @var int         $previewLimit
 * @var string      $extension
 * @var array       $breadcrumbs
 * @var string      $userRole
 */
$isEditorOrOwner = in_array($userRole, ['editor', 'owner'], true);
$pid = (int)$project['id'];
$fid = (int)$file['id'];
$uploadLimit = effectiveUploadLimit();
?>

<?php projectNav($project, $userRole, 'files'); ?>

<?php if (!empty($openConflicts)): ?>
    <div class="conflict-banner" role="alert">
        <strong>Unresolved conflict<?= count($openConflicts) === 1 ? '' : 's' ?>:</strong>
        <?php foreach ($openConflicts as $oc): ?>
            <a href="/projects/<?= (int)$project['id'] ?>/conflicts/<?= (int)$oc['id'] ?>"><?= e(($oc['folder_path'] !== '' ? $oc['folder_path'] . '/' : '') . $oc['filename']) ?></a>
        <?php endforeach; ?>
        <span class="text-muted small">- your upload is waiting. Open it to decide what to keep.</span>
    </div>
<?php endif; ?>

<!-- Breadcrumb Navigation -->
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/files">root</a></li>
        <?php foreach ($breadcrumbs as $crumb): ?>
            <li class="breadcrumb-item">
                <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($crumb['path']) ?>"><?= e($crumb['name']) ?></a>
            </li>
        <?php endforeach; ?>
        <li class="breadcrumb-item active" aria-current="page"><?= e($file['filename']) ?></li>
    </ol>
</nav>

<!-- File Preview Card -->
<div class="file-preview mb-4">
    <div class="file-preview-header">
        <div>
            <strong class="h5 mb-0 align-middle"><?= e($file['filename']) ?></strong>
            <span class="badge badge-info ml-2">v<?= e($version['version_number']) ?></span>
            <div class="text-muted small mt-1">
                <?= formatFileSize((int)$version['file_size']) ?> &bull;
                Uploaded <?= timeAgo($version['created_at']) ?> (<?= formatDate($version['created_at']) ?>) &bull;
                SHA-256: <code class="small" title="<?= e($version['sha256_hash']) ?>"><?= e(substr($version['sha256_hash'], 0, 12)) ?>...</code>
            </div>
            <?php if (!empty($version['note'])): ?>
                <div class="version-note mt-1">"<?= e($version['note']) ?>"</div>
            <?php endif; ?>
        </div>

        <div class="btn-group">
            <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/download" class="btn btn-sm btn-outline-primary">Download</a>
            <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/history" class="btn btn-sm btn-outline-secondary">History</a>
            <?php if ($isEditorOrOwner): ?>
                <button type="button" class="btn btn-sm btn-outline-success" data-toggle="modal" data-target="#replaceModal">
                    Replace
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="file-preview-content">
        <?php if ($isText): ?>
            <?php if ($truncated): ?>
                <div class="alert alert-warning alert-permanent small m-2">
                    Showing the first <?= formatFileSize($previewLimit) ?> of <?= formatFileSize((int)$version['file_size']) ?>.
                    <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/download">Download</a> the file to see all of it.
                </div>
            <?php endif; ?>
            <pre><code><?= e($content) ?></code></pre>
        <?php elseif ($isImage): ?>
            <div class="text-center p-3">
                <img src="/projects/<?= $pid ?>/files/<?= $fid ?>/download"
                     alt="<?= e($file['filename']) ?>"
                     class="img-fluid rounded border preview-image">
            </div>
        <?php else: ?>
            <div class="text-center py-5 text-muted">
                <h6 class="mt-3">Preview is not available for this file type<?= $extension !== '' ? ' (.' . e($extension) . ')' : '' ?></h6>
                <p class="small">You can download the file directly to view it on your computer.</p>
                <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/download" class="btn btn-primary btn-sm">
                    Download File (<?= formatFileSize((int)$version['file_size']) ?>)
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Replace Modal -->
<?php if ($isEditorOrOwner): ?>
<div class="modal fade" id="replaceModal" tabindex="-1" role="dialog" aria-labelledby="replaceModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form method="post" action="/projects/<?= $pid ?>/files/<?= $fid ?>/replace" enctype="multipart/form-data"
              class="js-upload-form" data-mode="replace" novalidate
              data-max-bytes="<?= e((string)$uploadLimit) ?>"
              data-expected-ext="<?= e($extension) ?>">
            <?= \App\Core\CSRF::field() ?>
            <!-- Optimistic concurrency: the server rejects the replacement if someone changed the file since this page loaded -->
            <input type="hidden" name="expected_version_id" value="<?= e($version['id']) ?>">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="replaceModalLabel">Replace "<?= e($file['filename']) ?>"</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">
                        This records a new version (v<?= e((string)((int)$version['version_number'] + 1)) ?>). Every earlier version stays in the history.
                        The replacement must be the same type<?= $extension !== '' ? ' (.' . e($extension) . ')' : '' ?>.
                    </p>

                    <div class="upload-zone mb-3">
                        <label for="replaceFile" class="upload-label mb-1">Click to choose the replacement file, or drop it here</label>
                        <input type="file" id="replaceFile" name="file" class="upload-input file-input-hidden">
                        <div class="text-muted small">Max size: <?= formatFileSize($uploadLimit) ?></div>
                    </div>

                    <ul class="upload-file-list list-unstyled small mb-3" aria-live="polite"></ul>

                    <div class="form-group mb-2">
                        <label for="replaceNote" class="small font-weight-bold">What changed? <span class="font-weight-normal text-muted">(optional)</span></label>
                        <input type="text" id="replaceNote" name="note" class="form-control form-control-sm" maxlength="500"
                               placeholder="e.g. Updated dashboard layout">
                    </div>

                    <div class="progress upload-progress d-none mb-2" style="height: 1.25rem;">
                        <div class="progress-bar" role="progressbar" style="width: 0%;" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">0%</div>
                    </div>
                    <div class="upload-feedback" aria-live="assertive"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary js-upload-cancel" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success js-upload-submit">Upload Replacement</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
