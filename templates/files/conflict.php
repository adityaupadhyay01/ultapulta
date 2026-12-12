<?php
/**
 * Edit Conflict Page
 *
 * @var array      $project
 * @var string     $userRole
 * @var array      $conflict      file_conflicts row (the user's pending upload)
 * @var array|null $file          The file (null if it was moved to Trash)
 * @var string     $filename
 * @var array|null $base          Version the user started from
 * @var array|null $theirs        The file's newest version
 * @var array|null $theirsAuthor
 * @var array|null $diff          TextMerge::diffRows() of theirs -> yours (text files only)
 * @var array|null $merge         TextMerge::merge3() result (text files only)
 */
$pid = (int)$project['id'];
$cid = (int)$conflict['id'];
$fid = (int)$conflict['file_id'];
$fileLive = $file !== null && $theirs !== null;
$expected = $theirs ? (int)$theirs['id'] : 0;
?>

<?php projectNav($project, $userRole, 'files'); ?>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/files">root</a></li>
        <?php if ($fileLive): ?>
            <?php $crumbPath = ''; ?>
            <?php foreach (array_filter(explode('/', (string)$file['folder_path']), 'strlen') as $part): ?>
                <?php $crumbPath = ($crumbPath === '') ? $part : $crumbPath . '/' . $part; ?>
                <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/files?path=<?= urlencode($crumbPath) ?>"><?= e($part) ?></a></li>
            <?php endforeach; ?>
            <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/files/<?= $fid ?>/preview"><?= e($filename) ?></a></li>
        <?php endif; ?>
        <li class="breadcrumb-item active" aria-current="page">Resolve conflict</li>
    </ol>
</nav>

<div class="card mb-3">
    <div class="card-header"><h5 class="mb-0">Conflict: <?= e($filename) ?></h5></div>
    <div class="card-body">
        <?php if ($fileLive): ?>
            <p class="mb-2">
                You started from <strong>version <?= $base ? (int)$base['version_number'] : '?' ?></strong>.
                While you were working, <strong><?= e($theirsAuthor['name'] ?? 'someone') ?></strong> saved
                <strong>version <?= (int)$theirs['version_number'] ?></strong> (<?= timeAgo($theirs['created_at']) ?>).
                Your upload has been kept, but it is not saved as a version yet.
            </p>
        <?php else: ?>
            <p class="mb-2">The file was moved to Trash after you started. You can keep your upload as a separate file or discard it.</p>
        <?php endif; ?>

        <table class="table table-sm mb-2 conflict-summary">
            <thead>
                <tr><th scope="col"></th><th scope="col">Version</th><th scope="col">By</th><th scope="col">Size</th><th scope="col">Note</th><th scope="col"></th></tr>
            </thead>
            <tbody>
                <?php if ($base): ?>
                    <tr>
                        <td>Started from</td>
                        <td>v<?= (int)$base['version_number'] ?></td>
                        <td><?= e(\App\Models\User::find($base['uploaded_by'])['name'] ?? '') ?></td>
                        <td><?= formatFileSize((int)$base['file_size']) ?></td>
                        <td><?= e($base['note'] ?? '') ?></td>
                        <td><a href="/projects/<?= $pid ?>/files/<?= $fid ?>/versions/<?= (int)$base['id'] ?>/download">Download</a></td>
                    </tr>
                <?php endif; ?>
                <?php if ($theirs): ?>
                    <tr>
                        <td><strong>Their version</strong></td>
                        <td>v<?= (int)$theirs['version_number'] ?></td>
                        <td><?= e($theirsAuthor['name'] ?? '') ?></td>
                        <td><?= formatFileSize((int)$theirs['file_size']) ?></td>
                        <td><?= e($theirs['note'] ?? '') ?></td>
                        <td><a href="/projects/<?= $pid ?>/files/<?= $fid ?>/versions/<?= (int)$theirs['id'] ?>/download">Download</a></td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <td><strong>Your version</strong></td>
                    <td>not saved</td>
                    <td>you</td>
                    <td><?= formatFileSize((int)$conflict['file_size']) ?></td>
                    <td><?= e($conflict['note'] ?? '') ?></td>
                    <td><a href="/projects/<?= $pid ?>/conflicts/<?= $cid ?>/download">Download</a></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<?php if ($diff !== null): ?>
<div class="card mb-3">
    <div class="card-header">
        Differences between their version and yours
        <span class="text-muted small">(- their lines, + your lines)</span>
    </div>
    <?php if (empty($diff['rows'])): ?>
        <div class="card-body">The two versions have the same text.</div>
    <?php else: ?>
        <div class="diff-view">
            <table class="diff-table">
                <?php foreach ($diff['rows'] as $row): ?>
                    <?php if ($row['type'] === 'gap'): ?>
                        <tr class="diff-gap"><td></td><td></td><td>...</td></tr>
                    <?php else: ?>
                        <tr class="<?= $row['type'] === '+' ? 'diff-add' : ($row['type'] === '-' ? 'diff-del' : '') ?>">
                            <td class="diff-num"><?= $row['old'] !== null ? (int)$row['old'] : '' ?></td>
                            <td class="diff-num"><?= $row['new'] !== null ? (int)$row['new'] : '' ?></td>
                            <td class="diff-line"><span class="diff-sign"><?= $row['type'] === ' ' ? '&nbsp;' : e($row['type']) ?></span><?= e($row['text']) ?></td>
                        </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
            </table>
        </div>
        <?php if ($diff['truncated']): ?>
            <div class="card-body small text-muted">The comparison is long; only the first part is shown. Download both versions to see everything.</div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header"><h5 class="mb-0">How do you want to resolve it?</h5></div>
    <div class="card-body">

        <form method="post" action="/projects/<?= $pid ?>/conflicts/<?= $cid ?>/resolve" class="resolve-option">
            <?= \App\Core\CSRF::field() ?>
            <input type="hidden" name="action" value="theirs">
            <input type="hidden" name="expected_current_version_id" value="<?= $expected ?>">
            <button type="submit" class="btn btn-outline-primary"
                    data-confirm="Discard your upload and keep the other version?">Keep their version</button>
            <span class="text-muted small">Your upload is discarded. Nothing else changes.</span>
        </form>

        <?php if ($fileLive): ?>
            <form method="post" action="/projects/<?= $pid ?>/conflicts/<?= $cid ?>/resolve" class="resolve-option">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="action" value="mine">
                <input type="hidden" name="expected_current_version_id" value="<?= $expected ?>">
                <button type="submit" class="btn btn-outline-primary">Save my version</button>
                <span class="text-muted small">Your upload becomes version <?= (int)$theirs['version_number'] + 1 ?>. Their version stays in the history.</span>
            </form>
        <?php endif; ?>

        <form method="post" action="/projects/<?= $pid ?>/conflicts/<?= $cid ?>/resolve" class="resolve-option">
            <?= \App\Core\CSRF::field() ?>
            <input type="hidden" name="action" value="both">
            <input type="hidden" name="expected_current_version_id" value="<?= $expected ?>">
            <button type="submit" class="btn btn-outline-primary">Keep both</button>
            <span class="text-muted small">Your upload is saved as a separate file next to the original.</span>
        </form>

        <?php if ($fileLive && $merge !== null): ?>
            <form method="post" action="/projects/<?= $pid ?>/conflicts/<?= $cid ?>/resolve" class="resolve-option resolve-merge">
                <?= \App\Core\CSRF::field() ?>
                <input type="hidden" name="action" value="merged">
                <input type="hidden" name="expected_current_version_id" value="<?= $expected ?>">
                <p class="mb-1"><strong>Combine both versions</strong></p>
                <?php if ($merge['conflicts'] === 0): ?>
                    <p class="small mb-2">Your changes and theirs touch different lines, so they were combined automatically. Check the text and save.</p>
                <?php else: ?>
                    <p class="small mb-2">
                        Changes that do not overlap were combined automatically.
                        <strong><?= (int)$merge['conflicts'] ?> place<?= $merge['conflicts'] === 1 ? '' : 's' ?></strong>
                        changed on both sides. They are marked like this:
                    </p>
                    <pre class="merge-help">&lt;&lt;&lt;&lt;&lt;&lt;&lt; their version
their lines
=======
your lines
&gt;&gt;&gt;&gt;&gt;&gt;&gt; your version</pre>
                    <p class="small mb-2">Edit each marked part to what it should be and remove the marker lines. The text cannot be saved while markers remain.</p>
                <?php endif; ?>
                <label for="merged_text" class="sr-only">Combined text</label>
                <textarea id="merged_text" name="merged_text" class="form-control merge-editor" spellcheck="false"
                          rows="<?= min(30, max(8, substr_count($merge['text'], "\n") + 2)) ?>"><?= e($merge['text']) ?></textarea>
                <div class="form-group mt-2 mb-2">
                    <label for="merge_note" class="small">Version note (optional)</label>
                    <input type="text" id="merge_note" name="note" class="form-control form-control-sm" maxlength="500"
                           placeholder="Merged my changes with v<?= (int)$theirs['version_number'] ?>">
                </div>
                <button type="submit" class="btn btn-primary">Save combined version</button>
            </form>
        <?php elseif ($fileLive): ?>
            <p class="small text-muted mb-0">This file type cannot be combined in the browser. Download both versions, combine them on your computer, then choose "Save my version" or upload the result as a replacement.</p>
        <?php endif; ?>
    </div>
</div>
