<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
requireLogin('docente');

$user        = currentUser();
$pdo         = getDB();
$estudianteId = (int)($_GET['estudiante_id'] ?? 0);

// Comment submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['comentar'])) {
    verifyCsrf();
    $entregableId = (int)$_POST['entregable_id'];
    $comentario   = sanitize($_POST['comentario']);

    // El id del entregable viene del formulario y no se comprobaba: un
    // docente podía calificar el trabajo de un estudiante de otro
    // colegio, borrando el comentario de la docente que sí lo tiene, y
    // el estudiante recibía la notificación firmada por quien no era.
    if (!entregableEnAulasDe((int)$user['id'], 'docente', $entregableId)) {
        setFlash('error', 'Ese entregable no es de ninguna de tus aulas.');
        redirect(BASE_URL . '/docente/portafolios.php');
    }

    // ── Rúbrica ───────────────────────────────────────────────
    // Antes se guardaba un número suelto de 1 a 5 y no quedaba dicho
    // por qué: dos docentes calificaban el mismo trabajo con criterios
    // distintos y el estudiante no sabía en qué había fallado.
    //
    // Los criterios se leen de la base y NO del formulario: si vinieran
    // del cliente, cualquiera podría inventarse un criterio o subir el
    // puntaje máximo.
    $stmtMod = $pdo->prepare('SELECT modulo_id FROM entregables WHERE id = ?');
    $stmtMod->execute([$entregableId]);
    $moduloId  = (int)$stmtMod->fetchColumn();
    $criterios = $moduloId ? getCriteriosByModulo($moduloId) : [];

    $suma = 0;
    $maximo = 0;

    if ($criterios) {
        $puntosEnviados = $_POST['criterio'] ?? [];
        $ins = $pdo->prepare(
            'INSERT INTO entregable_criterios (entregable_id, criterio_id, puntos)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE puntos = VALUES(puntos)'
        );
        foreach ($criterios as $c) {
            $max = (int)$c['puntos_max'];
            $maximo += $max;
            // Se recorta al máximo del criterio: el select del formulario
            // ya lo limita, pero un POST a mano no.
            $p = max(0, min($max, (int)($puntosEnviados[$c['id']] ?? 0)));
            $suma += $p;
            $ins->execute([$entregableId, (int)$c['id'], $p]);
        }
        $calificacion = rubricaEstrellas($suma, $maximo);
    } else {
        // Módulo sin rúbrica: se conserva el desplegable de estrellas.
        $calificacion = max(0, min(5, (int)($_POST['calificacion'] ?? 0)));
    }

    $pdo->prepare("UPDATE entregables SET comentario_docente=?, calificacion=?, comentado_por=? WHERE id=?")
        ->execute([$comentario, $calificacion, $user['id'], $entregableId]);

    // Notify student
    try {
        $ent = $pdo->prepare('SELECT e.estudiante_id, m.titulo FROM entregables e JOIN modulos m ON m.id=e.modulo_id WHERE e.id=?');
        $ent->execute([$entregableId]);
        $entRow = $ent->fetch();
        if ($entRow) {
            $stars = $calificacion > 0 ? " ({$calificacion}★)" : '';
            $pdo->prepare(
                'INSERT INTO notificaciones (usuario_id,tipo,titulo,mensaje,url)
                 VALUES (?,?,?,?,?)'
            )->execute([
                $entRow['estudiante_id'],
                'mensaje',
                'Tu docente calificó tu entregable',
                trim(($user['nombre'] ?? '') . ' ' . ($user['apellido'] ?? '')) . ' comentó tu trabajo en "' . $entRow['titulo'] . '"' . $stars,
                BASE_URL . '/estudiante/portafolio.php'
            ]);
        }
    } catch (\Throwable $e) {}

    redirect(BASE_URL . '/docente/portafolios.php?estudiante_id='.$estudianteId.'&ok=1');
}

$entregables = [];
$estudiante  = null;

// El id llega por la URL. Sin esta comprobación bastaba cambiar el
// número para leer el portafolio de cualquier estudiante del país.
if ($estudianteId && !estudianteEnAulasDe((int)$user['id'], 'docente', $estudianteId)) {
    setFlash('error', 'Ese estudiante no está en ninguna de tus aulas.');
    redirect(BASE_URL . '/docente/portafolios.php');
}

if ($estudianteId) {
    $stmt = $pdo->prepare("SELECT id, nombre, apellido FROM usuarios WHERE id=? AND rol='estudiante'");
    $stmt->execute([$estudianteId]);
    $estudiante = $stmt->fetch();

    if ($estudiante) {
        $stmt2 = $pdo->prepare("
            SELECT e.*, m.titulo as modulo_titulo, c.nombre as curso_nombre, c.color_hex, c.icono,
                   u.nombre as comentador_nombre
            FROM entregables e
            JOIN modulos m ON m.id = e.modulo_id
            JOIN cursos c ON c.id = m.curso_id
            LEFT JOIN usuarios u ON u.id = e.comentado_por
            WHERE e.estudiante_id = ?
            ORDER BY c.id, e.subido_en DESC
        ");
        $stmt2->execute([$estudianteId]);
        $entregables = $stmt2->fetchAll();
    }
}

$pageTitle = $estudiante ? 'Portafolio de '.$estudiante['nombre'] : 'Portafolios';
$activeNav = 'dashboard';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
  <?php if (isset($_GET['ok'])): ?>
    <div style="background:#22c55e22; border:1px solid #22c55e44; color:#22c55e; border-radius:10px; padding:12px 16px; margin-bottom:20px; font-size:14px;">
      Comentario guardado correctamente.
    </div>
  <?php endif; ?>

  <?php if ($estudiante): ?>
    <div style="margin-bottom:20px;">
      <a href="index.php" style="color:var(--text-secondary); font-size:13px; text-decoration:none;">← Dashboard</a>
    </div>
    <div class="card" style="margin-bottom:24px;">
      <h1 style="font-family:'Syne',sans-serif; font-size:22px; font-weight:800; color:var(--text-primary);">
        Portafolio de <?= sanitize($estudiante['nombre'].' '.$estudiante['apellido']) ?>
      </h1>
      <p style="color:var(--text-secondary); font-size:13px; margin-top:4px;"><?= count($entregables) ?> entregable(s)</p>
    </div>

    <?php if (empty($entregables)): ?>
      <div style="text-align:center; padding:60px;">
        <div class="empty-icon"><i data-lucide="folder-open" style="width:56px;height:56px;opacity:.4"></i></div>
        <p style="color:var(--text-secondary);">Este estudiante aún no ha subido entregables.</p>
      </div>
    <?php else: ?>
      <div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:20px;">
        <?php foreach ($entregables as $ent): ?>
        <div class="card" style="padding:20px;">
          <!-- Course badge -->
          <span class="chip-curso" style="background:<?= $ent['color_hex'] ?>22;color:<?= $ent['color_hex'] ?>;border:1px solid <?= $ent['color_hex'] ?>44">
            <?= iconoCurso($ent['icono']) ?> <?= sanitize($ent['curso_nombre']) ?>
          </span>
          <h3 style="font-size:15px; font-weight:600; color:var(--text-primary); margin:10px 0 4px;"><?= sanitize($ent['modulo_titulo']) ?></h3>
          <p style="font-size:11px; color:var(--text-secondary); margin-bottom:12px;">
            <?= sanitize($ent['formato']) ?> · <?= date('d/m/Y', strtotime($ent['subido_en'])) ?>
          </p>

          <!-- Thumbnail / Preview -->
          <?php if ($ent['archivo_url']): ?>
          <?php $fmt = strtolower($ent['formato'] ?? ''); $isPdf = $fmt === 'pdf'; $isImg = in_array($fmt, ['jpg','jpeg','png','gif','webp','imagen']); ?>
          <?php if ($isImg): ?>
          <a href="<?= sanitize($ent['archivo_url']) ?>" target="_blank">
            <img src="<?= sanitize($ent['archivo_url']) ?>" alt="Entregable"
                 style="width:100%; height:140px; object-fit:cover; border-radius:10px; margin-bottom:12px; border:1px solid var(--bg-border);">
          </a>
          <?php elseif ($isPdf): ?>
          <div style="background:var(--bg-elevated);border-radius:10px;padding:6px;margin-bottom:12px">
            <embed src="<?= sanitize($ent['archivo_url']) ?>#toolbar=0&navpanes=0" type="application/pdf"
                   style="width:100%;height:140px;border:none;border-radius:8px;pointer-events:none">
          </div>
          <a href="<?= sanitize($ent['archivo_url']) ?>" target="_blank"
             style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--blue);margin-bottom:12px;text-decoration:none">
            <i data-lucide="file-text" style="width:12px;height:12px"></i> Abrir PDF
          </a>
          <?php else: ?>
          <a href="<?= sanitize($ent['archivo_url']) ?>" target="_blank"
             style="display:flex;align-items:center;gap:6px;font-size:13px;color:var(--accent);margin-bottom:12px;text-decoration:none;font-weight:600">
            <i data-lucide="download" style="width:14px;height:14px"></i> Descargar archivo
          </a>
          <?php endif; ?>
          <?php endif; ?>

          <!-- Existing comment -->
          <?php if ($ent['comentario_docente']): ?>
          <div style="background:var(--bg-elevated); border-radius:8px; padding:10px; margin-bottom:12px;">
            <p style="font-size:12px; color:var(--text-secondary); margin-bottom:4px;">Tu comentario:</p>
            <p style="font-size:13px; color:var(--text-primary);"><?= sanitize($ent['comentario_docente']) ?></p>
            <?php if ($ent['calificacion']): ?>
            <p style="color:var(--gold); font-size:14px; margin-top:4px;"><span class="star-rating"><?= str_repeat('<i data-lucide="star" style="width:13px;height:13px;fill:var(--gold);color:var(--gold)"></i>', (int)$ent['calificacion']) ?></span></p>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <!-- Comment form -->
          <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="comentar" value="1">
            <input type="hidden" name="entregable_id" value="<?= $ent['id'] ?>">
            <textarea name="comentario" rows="2" placeholder="Escribe un comentario..."
              style="width:100%; background:var(--bg-elevated); border:1px solid var(--bg-border); border-radius:8px; padding:8px; color:var(--text-primary); font-size:13px; resize:vertical; margin-bottom:8px;"><?= sanitize($ent['comentario_docente'] ?? '') ?></textarea>
            <?php
              $criterios = getCriteriosByModulo((int)$ent['modulo_id']);
              $notas     = $criterios ? getNotasCriterio((int)$ent['id']) : [];
            ?>

            <?php if ($criterios): ?>
            <div style="border:1px solid var(--bg-border); border-radius:8px; padding:10px; margin-bottom:10px;">
              <div style="font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); margin-bottom:8px;">Rúbrica</div>
              <?php foreach ($criterios as $c): $max = (int)$c['puntos_max']; ?>
              <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px;">
                <label for="c<?= (int)$ent['id'] ?>_<?= (int)$c['id'] ?>"
                       style="flex:1; font-size:12px; color:var(--text-primary);"
                       title="<?= sanitize($c['descripcion'] ?? '') ?>">
                  <?= sanitize($c['nombre']) ?>
                  <?php if (!empty($c['competencia_codigo'])): ?>
                  <!-- El código de la competencia va aquí para que el
                       docente vea, mientras califica, a qué parte del
                       registro auxiliar va a parar este puntaje. -->
                  <span style="display:inline-block;margin-left:4px;padding:1px 5px;border-radius:4px;
                               background:var(--bg-elevated);border:1px solid var(--bg-border);
                               font-size:10px;color:var(--text-muted);cursor:help"
                        title="<?= sanitize($c['competencia_nombre']) ?>"><?= sanitize($c['competencia_codigo']) ?></span>
                  <?php endif; ?>
                </label>
                <select id="c<?= (int)$ent['id'] ?>_<?= (int)$c['id'] ?>"
                        name="criterio[<?= (int)$c['id'] ?>]"
                        style="background:var(--bg-elevated); border:1px solid var(--bg-border); color:var(--text-primary); border-radius:6px; padding:4px 6px; font-size:12px;">
                  <?php for ($p = 0; $p <= $max; $p++): ?>
                  <option value="<?= $p ?>" <?= (int)($notas[$c['id']]['puntos'] ?? 0) === $p ? 'selected' : '' ?>><?= $p ?></option>
                  <?php endfor; ?>
                </select>
                <span style="font-size:11px; color:var(--text-muted); width:24px;">/<?= $max ?></span>
              </div>
              <?php endforeach; ?>
            </div>
            <button type="submit" class="btn-primary" style="width:100%; padding:8px; font-size:13px;">Guardar calificación</button>

            <?php else: ?>
            <div style="display:flex; align-items:center; gap:10px;">
              <select name="calificacion" style="background:var(--bg-elevated); border:1px solid var(--bg-border); color:var(--text-primary); border-radius:6px; padding:6px;">
                <option value="0">Sin calificar</option>
                <option value="1" <?= $ent['calificacion']==1?'selected':'' ?>>★ 1</option>
                <option value="2" <?= $ent['calificacion']==2?'selected':'' ?>>★★ 2</option>
                <option value="3" <?= $ent['calificacion']==3?'selected':'' ?>>★★★ 3</option>
                <option value="4" <?= $ent['calificacion']==4?'selected':'' ?>>★★★★ 4</option>
                <option value="5" <?= $ent['calificacion']==5?'selected':'' ?>>★★★★★ 5</option>
              </select>
              <button type="submit" class="btn-primary" style="flex:1; padding:8px; font-size:13px;">Guardar</button>
            </div>
            <?php endif; ?>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  <?php else: ?>
    <div class="card">
      <p style="color:var(--text-secondary);">Selecciona un estudiante desde <a href="index.php" style="color:var(--blue);">el dashboard</a>.</p>
    </div>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
