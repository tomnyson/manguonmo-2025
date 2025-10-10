<?php
/*************************************************
 * Simple Kanban (PHP + MySQL + Bootstrap) — single file
 * - Drag & drop between columns
 * - Reorder within columns
 * - Drop-to-top zones for each column (Todo/Doing/Done)
 * - Add, rename, delete
 * - CSRF protection
 * - Auto-creates table
 **************************************************/
session_start();
phpinfo();
/* ===== DB CONFIG (edit these) ===== */
$DB_HOST = 'localhost';
$DB_NAME = 'manguonmo';
$DB_USER = 'root';
$DB_PASS = '';
$DB_CHARSET = 'utf8mb4';

/* ===== PDO + TABLE INIT ===== */
try {
  $pdo = new PDO(
    "mysql:host={$DB_HOST};dbname={$DB_NAME};charset={$DB_CHARSET}",
    $DB_USER, $DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
  );
} catch (PDOException $e) {
  http_response_code(500);
  echo "<h1>DB connect failed</h1><pre>".htmlspecialchars($e->getMessage())."</pre>";
  exit;
}
$pdo->exec("
CREATE TABLE IF NOT EXISTS kanban_cards (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  status ENUM('todo','doing','done') NOT NULL DEFAULT 'todo',
  sort INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET={$DB_CHARSET};
");

/* ===== CSRF ===== */
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
function csrf_ok() { return isset($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? ''); }
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ===== HELPERS ===== */
function next_sort(PDO $pdo, $status){
  $stmt = $pdo->prepare("SELECT COALESCE(MAX(sort),0)+1 AS ns FROM kanban_cards WHERE status = ?");
  $stmt->execute([$status]);
  return (int)$stmt->fetchColumn();
}
function save_column_order(PDO $pdo, $status, array $ids){
  $pdo->beginTransaction();
  try {
    $i = 1;
    $stmt = $pdo->prepare("UPDATE kanban_cards SET sort = ?, status = ? WHERE id = ?");
    foreach ($ids as $id) {
      $stmt->execute([$i*10, $status, (int)$id]); // 10,20,30...
      $i++;
    }
    $pdo->commit();
    return true;
  } catch (Throwable $e) {
    $pdo->rollBack();
    return false;
  }
}

/* ===== AJAX (JSON) ===== */
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['ajax']) && csrf_ok()) {
  header('Content-Type: application/json; charset=utf-8');
  $action = $_POST['action'] ?? '';

  if ($action === 'add') {
    $title  = trim($_POST['title'] ?? '');
    $status = in_array($_POST['status'] ?? 'todo', ['todo','doing','done'], true) ? $_POST['status'] : 'todo';
    if ($title !== '') {
      $stmt = $pdo->prepare("INSERT INTO kanban_cards (title,status,sort) VALUES (?,?,?)");
      $stmt->execute([$title, $status, next_sort($pdo, $status)]);
      echo json_encode(['ok'=>1, 'id'=>$pdo->lastInsertId()]); exit;
    }
    echo json_encode(['ok'=>0,'msg'=>'Empty title']); exit;
  }

  if ($action === 'rename') {
    $id = (int)($_POST['id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    if ($id>0 && $title!=='') {
      $pdo->prepare("UPDATE kanban_cards SET title=? WHERE id=?")->execute([$title,$id]);
      echo json_encode(['ok'=>1]); exit;
    }
    echo json_encode(['ok'=>0,'msg'=>'Invalid']); exit;
  }

  if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id>0) {
      $pdo->prepare("DELETE FROM kanban_cards WHERE id=?")->execute([$id]);
      echo json_encode(['ok'=>1]); exit;
    }
    echo json_encode(['ok'=>0]); exit;
  }

  if ($action === 'saveColumn') { // persist order of a column
    $status = $_POST['status'] ?? 'todo';
    if (!in_array($status, ['todo','doing','done'], true)) { echo json_encode(['ok'=>0,'msg'=>'bad status']); exit; }
    $ids = $_POST['ids'] ?? [];
    if (!is_array($ids)) $ids = [];
    $ids = array_values(array_map('intval', $ids));
    echo json_encode(['ok' => save_column_order($pdo, $status, $ids) ? 1 : 0]); exit;
  }

  if ($action === 'moveOne') { // fallback: move single card to column end
    $id = (int)($_POST['id'] ?? 0);
    $status = $_POST['status'] ?? 'todo';
    if ($id>0 && in_array($status,['todo','doing','done'], true)) {
      $pdo->prepare("UPDATE kanban_cards SET status=?, sort=? WHERE id=?")->execute([$status, next_sort($pdo,$status), $id]);
      echo json_encode(['ok'=>1]); exit;
    }
    echo json_encode(['ok'=>0]); exit;
  }

  echo json_encode(['ok'=>0,'msg'=>'unknown action']); exit;
}

/* ===== READ ALL CARDS ===== */
$cols = ['todo'=>[], 'doing'=>[], 'done'=>[]];
$stmt = $pdo->query("SELECT * FROM kanban_cards ORDER BY status, sort, id");
foreach ($stmt as $r) { $cols[$r['status']][] = $r; }

?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Kanban (PHP + MySQL + Bootstrap)</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    /* .kanban { gap: 1rem; } */
    .kanban-col { background:#f8fafc; border:1px solid #e5e7eb; border-radius:.75rem; padding:.75rem; min-height: 60vh; }
    .kanban-col.drag-over { outline: 2px dashed #0d6efd; outline-offset: -6px; }
    .kanban-header { display:flex; align-items:center; gap:.5rem; margin:.25rem .25rem .5rem; }
    .badge-pill { border-radius: 50rem; }
    .card-item { cursor:grab; }
    .card-item.dragging { opacity:.5; }
    .ghost { border:2px dashed #cbd5e1; background:#fff; height:52px; border-radius:.5rem; margin-bottom:.5rem; }
    .card-actions .btn { padding: .1rem .4rem; }
    .small-muted { color:#6b7280; font-size:.825rem; }
    /* Top-of-column drop zones */
    .top-drop{ height:10px; margin-bottom:.25rem; border-radius:.5rem; }
    .top-drop.active{ outline:2px dashed #0d6efd; outline-offset:-2px; }
  </style>
</head>
<body class="bg-light">
<div class="container py-4">
  <div class="d-flex align-items-center mb-3">
    <h1 class="h4 mb-0">Simple Kanban</h1>
    <div class="ms-auto d-flex gap-2">
      <form class="d-flex" id="addForm">
        <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
        <input type="hidden" name="ajax" value="1">
        <input type="hidden" name="action" value="add">
        <input class="form-control form-control-sm" name="title" placeholder="New task..." required>
        <select class="form-select form-select-sm ms-2" name="status">
          <option value="todo">To do</option>
          <option value="doing">Doing</option>
          <option value="done">Done</option>
        </select>
        <button class="btn btn-primary btn-sm ms-2">Add</button>
      </form>
    </div>
  </div>

  <div class="row kanban">
    <?php
      $meta = [
        'todo'  => ['title'=>'To do','badge'=>'secondary'],
        'doing' => ['title'=>'Doing','badge'=>'warning'],
        'done'  => ['title'=>'Done','badge'=>'success'],
      ];
      foreach (['todo','doing','done'] as $st):
        $m = $meta[$st];
        $count = count($cols[$st]);
    ?>
    <div class="col-12 col-md-4">
      <div class="kanban-col" data-status="<?=$st?>">
        <div class="kanban-header">
          <strong><?=$m['title']?></strong>
          <span class="badge bg-<?=$m['badge']?> badge-pill" data-count="<?=$st?>"><?=$count?></span>
        </div>

        <div class="kanban-list" data-status="<?=$st?>">
          <!-- top drop zone -->
          <div class="top-drop" data-status="<?=$st?>"></div>

          <?php foreach ($cols[$st] as $c): ?>
            <div class="card mb-2 card-item" draggable="true" data-id="<?=$c['id']?>">
              <div class="card-body py-2 d-flex align-items-center">
                <form class="flex-grow-1 d-flex align-items-center gap-2 renameForm" data-id="<?=$c['id']?>">
                  <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
                  <input type="hidden" name="ajax" value="1">
                  <input type="hidden" name="action" value="rename">
                  <input type="hidden" name="id" value="<?=$c['id']?>">
                  <input name="title" class="form-control form-control-sm" value="<?=h($c['title'])?>">
                </form>
                <div class="card-actions ms-2">
                  <button class="btn btn-outline-danger btn-sm deleteBtn" data-id="<?=$c['id']?>" title="Delete">🗑️</button>
                </div>
              </div>
              <div class="card-footer py-1 small-muted">
                #<?=$c['id']?> • <?=h($c['status'])?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
const CSRF = "<?=h($_SESSION['csrf'])?>";
function postForm(data){ return fetch(location.href, { method:'POST', body:data }); }
function jsonPost(obj){
  const fd = new FormData();
  Object.entries(obj).forEach(([k,v])=>{
    if (Array.isArray(v)) v.forEach(x=>fd.append(k+'[]', x));
    else fd.append(k, v);
  });
  return postForm(fd).then(r=>r.json());
}
function bumpCounts(){
  document.querySelectorAll('.kanban-list').forEach(list=>{
    const st = list.dataset.status;
    const n  = list.querySelectorAll('.card-item').length;
    const b  = document.querySelector('.badge[data-count="'+st+'"]');
    if (b) b.textContent = n;
  });
}

/* Add task */
document.getElementById('addForm').addEventListener('submit', async (e)=>{
  e.preventDefault();
  const fd = new FormData(e.target);
  const res = await postForm(fd).then(r=>r.json());
  if (res.ok) location.reload();
});

/* Rename on blur/enter */
document.querySelectorAll('.renameForm').forEach(form=>{
  const input = form.querySelector('input[name="title"]');
  input.addEventListener('keydown', e=>{
    if (e.key==='Enter'){ e.preventDefault(); form.dispatchEvent(new Event('submit')); }
  });
  form.addEventListener('submit', async (e)=>{
    e.preventDefault();
    const fd = new FormData(form);
    const res = await postForm(fd).then(r=>r.json());
    if (!res.ok) alert('Rename failed');
  });
});

/* Delete */
document.querySelectorAll('.deleteBtn').forEach(btn=>{
  btn.addEventListener('click', async ()=>{
    if (!confirm('Delete this card?')) return;
    const res = await jsonPost({ajax:1, action:'delete', id:btn.dataset.id, csrf:CSRF});
    if (res.ok) {
      const card = btn.closest('.card-item');
      const list = card.parentNode; // .kanban-list
      card.remove();
      bumpCounts();
      saveColumn(list); // persist order after deletion
    }
  });
});

/* Drag & Drop core */
let dragged = null, ghost = document.createElement('div');
ghost.className = 'ghost';

document.querySelectorAll('.card-item').forEach(card=>{
  card.addEventListener('dragstart', e=>{
    dragged = card;
    card.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', card.dataset.id);
  });
  card.addEventListener('dragend', ()=>{
    dragged && dragged.classList.remove('dragging');
    dragged = null;
    document.querySelectorAll('.ghost').forEach(g=>g.remove());
    document.querySelectorAll('.kanban-col').forEach(c=>c.classList.remove('drag-over'));
    document.querySelectorAll('.top-drop').forEach(z=>z.classList.remove('active'));
  });
});

document.querySelectorAll('.kanban-list').forEach(list=>{
  list.addEventListener('dragover', e=>{
    e.preventDefault();
    const after = getDragAfterElement(list, e.clientY);
    if (!list.contains(ghost)) list.appendChild(ghost);
    const topDrop = list.querySelector('.top-drop');
    // keep ghost below top-drop
    if (after == null) list.appendChild(ghost);
    else list.insertBefore(ghost, after);
    list.closest('.kanban-col').classList.add('drag-over');
    // deactivate top-drop highlight when hovering items
    topDrop && topDrop.classList.remove('active');
  });
  list.addEventListener('dragleave', ()=>{
    list.closest('.kanban-col').classList.remove('drag-over');
  });
  list.addEventListener('drop', async e=>{
    e.preventDefault();
    list.closest('.kanban-col').classList.remove('drag-over');
    if (!dragged) return;
    if (list.contains(ghost)) list.insertBefore(dragged, ghost);
    else list.appendChild(dragged);
    ghost.remove();
    bumpedStatusFooter(dragged, list.dataset.status);
    bumpCounts();
    await saveColumn(list);
  });
});

/* Top-of-column drop zones (insert at index 0) */
document.querySelectorAll('.top-drop').forEach(zone=>{
  const status = zone.dataset.status;

  zone.addEventListener('dragover', e=>{
    e.preventDefault();
    zone.classList.add('active');
    zone.closest('.kanban-col').classList.add('drag-over');
  });
  zone.addEventListener('dragleave', ()=>{
    zone.classList.remove('active');
    zone.closest('.kanban-col').classList.remove('drag-over');
  });
  zone.addEventListener('drop', async e=>{
    e.preventDefault();
    zone.classList.remove('active');
    zone.closest('.kanban-col').classList.remove('drag-over');
    if (!dragged) return;

    const list = zone.parentElement; // .kanban-list
    // Insert dragged card as the very first (after .top-drop)
    list.insertBefore(dragged, zone.nextElementSibling);
    document.querySelectorAll('.ghost').forEach(g=>g.remove());
    bumpedStatusFooter(dragged, status);
    bumpCounts();
    await saveColumn(list);
  });
});

function bumpedStatusFooter(card, status){
  const footer = card.querySelector('.card-footer');
  if (footer) footer.textContent = '#' + card.dataset.id + ' • ' + status;
}
function getDragAfterElement(container, y){
  const els = [...container.querySelectorAll('.card-item:not(.dragging)')];
  return els.reduce((closest, child)=>{
    const box = child.getBoundingClientRect();
    const offset = y - box.top - box.height / 2;
    if (offset < 0 && offset > closest.offset) return { offset, element: child };
    else return closest;
  }, { offset: Number.NEGATIVE_INFINITY }).element;
}
async function saveColumn(listEl){
  const status = listEl.dataset.status;
  const ids = [...listEl.querySelectorAll('.card-item')].map(c=>c.dataset.id);
  const res = await jsonPost({ ajax:1, action:'saveColumn', status, ids, csrf:CSRF });
  if (!res.ok && ids.length && dragged) {
    // fallback: at least move the last dragged card to column end
    await jsonPost({ ajax:1, action:'moveOne', id:dragged.dataset.id, status, csrf:CSRF });
  }
}
</script>
</body>
</html>