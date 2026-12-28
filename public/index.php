<?php
ob_start();
session_start();
date_default_timezone_set('America/Recife');

// Conexão com o banco (fornece $conexao mysqli)
@include_once __DIR__ . '/../includes/conexao.php';
$dbPronto = (isset($conexao) && ($conexao instanceof mysqli) && !$conexao->connect_errno);

$areasNomes = [
    'laboratorio'   => 'Laboratório',
    'bioquimica'    => 'Bioquímica',
    'cq'            => 'Controle de Qualidade (CQ)',
    'hematologia'   => 'Hematologia',
    'bacteriologia' => 'Bacteriologia',
    'pre_analitico' => 'Pré-analítico',
];

function sortearPerguntaCredenciamento(?mysqli $conexao): array {
    if ($conexao) {
        $sql = "SELECT id, area, enunciado, alternativa_a, alternativa_b, alternativa_c, alternativa_d, correta, explicacao
                FROM perguntas
                WHERE ativo = 1
                ORDER BY RAND()
                LIMIT 1";
        if ($res = @$conexao->query($sql)) {
            if ($row = $res->fetch_assoc()) {
                return $row;
            }
        }
    }

    // Pergunta de fallback enquanto o banco não estiver conectado ou populado
    return [
        'id' => 0,
        'area' => 'pre_analitico',
        'enunciado' => 'Qual é o principal impacto da hemólise acentuada na amostra sérica de bioquímica?',
        'alternativa_a' => 'Elevação falsa do potássio (K+) e da LDH.',
        'alternativa_b' => 'Redução automática do sódio para zero.',
        'alternativa_c' => 'Nenhuma interferência nos exames laboratoriais.',
        'alternativa_d' => 'Aumento imediato da contagem de plaquetas.',
        'correta' => 'A',
        'explicacao' => 'O rompimento das hemácias libera potássio e LDH intracelulares no soro/plasma.'
    ];
}

// Reiniciar credenciamento (se solicitado)
if (isset($_GET['nova_pergunta'])) {
    unset($_SESSION['labnim_liberado'], $_SESSION['labnim_pergunta']);
    header('Location: index.php');
    exit;
}

$feedback = '';
$feedbackTipo = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao']) && $_POST['acao'] === 'responder_credenciamento') {
    $nomeJogador = trim(mb_substr($_POST['jogador'] ?? 'Visitante', 0, 80, 'UTF-8')) ?: 'Visitante';
    $resposta = strtoupper(trim($_POST['alternativa'] ?? ''));
    $perguntaAtual = $_SESSION['labnim_pergunta'] ?? null;

    $_SESSION['labnim_jogador'] = $nomeJogador;

    if ($perguntaAtual && in_array($resposta, ['A', 'B', 'C', 'D'], true)) {
        if ($resposta === strtoupper($perguntaAtual['correta'])) {
            $_SESSION['labnim_liberado'] = true;
            $feedback = 'Resposta correta! Partida liberada no cenário Iniciante (3 pilhas, até 4 peças por pilha).';
            $feedbackTipo = 'ok';
        } else {
            $_SESSION['labnim_liberado'] = false;
            $feedback = 'Resposta incorreta. ' . ($perguntaAtual['explicacao'] ?: 'Tente uma nova pergunta para liberar a partida.');
            $feedbackTipo = 'erro';
            $_SESSION['labnim_pergunta'] = sortearPerguntaCredenciamento($dbPronto ? $conexao : null);
        }
    }
}

if (empty($_SESSION['labnim_pergunta'])) {
    $_SESSION['labnim_pergunta'] = sortearPerguntaCredenciamento($dbPronto ? $conexao : null);
}

$pergunta = $_SESSION['labnim_pergunta'];
$liberado = !empty($_SESSION['labnim_liberado']);
$nomeSalvo = $_SESSION['labnim_jogador'] ?? '';
$areaLabel = $areasNomes[$pergunta['area']] ?? 'Laboratório';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Labnim · Credenciamento</title>
  <style>
    :root {
      --bg: #f1f6fb;
      --surface: #ffffff;
      --line: #d8e4ee;
      --ink: #203444;
      --muted: #64798a;
      --brand: #35759b;
      --brand-hover: #275e7f;
      --ok-bg: #eaf7f0;
      --ok-ink: #216e4e;
      --err-bg: #fdf0ef;
      --err-ink: #9c3d3d;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      padding: 20px 14px;
      font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
      background: linear-gradient(145deg, #f5f9fc 0%, #e4edf5 100%);
      color: var(--ink);
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .card {
      width: 100%;
      max-width: 580px;
      background: var(--surface);
      border: 1px solid var(--line);
      border-radius: 24px;
      padding: 24px 22px;
      box-shadow: 0 10px 28px rgba(32, 52, 68, 0.08);
    }
    .top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      padding-bottom: 14px;
      border-bottom: 1px solid var(--line);
    }
    .kicker {
      font-size: 10px;
      font-weight: 800;
      letter-spacing: 0.9px;
      text-transform: uppercase;
      color: var(--brand);
    }
    h1 {
      margin: 2px 0 0;
      font-size: 22px;
    }
    .badge {
      padding: 5px 10px;
      border-radius: 999px;
      background: #e9f3f9;
      color: var(--brand);
      font-size: 11px;
      font-weight: 700;
      white-space: nowrap;
    }
    .subtitle {
      margin: 12px 0 16px;
      font-size: 13.5px;
      color: var(--muted);
      line-height: 1.45;
    }
    .feedback {
      margin-bottom: 14px;
      padding: 11px 13px;
      border-radius: 12px;
      font-size: 13px;
      font-weight: 600;
      line-height: 1.4;
    }
    .feedback.ok { background: var(--ok-bg); color: var(--ok-ink); border: 1px solid #b9e2cd; }
    .feedback.erro { background: var(--err-bg); color: var(--err-ink); border: 1px solid #f0c2c2; }
    .field {
      display: flex;
      flex-direction: column;
      gap: 5px;
      margin-bottom: 14px;
    }
    .field label {
      font-size: 11px;
      font-weight: 800;
      color: var(--muted);
      letter-spacing: 0.5px;
      text-transform: uppercase;
    }
    .field input[type="text"] {
      height: 40px;
      padding: 0 12px;
      border: 1px solid #cbd9e6;
      border-radius: 12px;
      font-size: 14px;
      color: var(--ink);
      background: #f8fbfe;
    }
    .question-box {
      padding: 14px;
      border-radius: 16px;
      background: #f6fafd;
      border: 1px solid #dce8f2;
      margin-bottom: 14px;
    }
    .question-text {
      margin: 6px 0 12px;
      font-size: 14.5px;
      font-weight: 600;
      line-height: 1.45;
    }
    .options {
      display: grid;
      gap: 8px;
    }
    .opt {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 10px 12px;
      border: 1px solid #d4e2ed;
      border-radius: 12px;
      background: #ffffff;
      cursor: pointer;
      font-size: 13.5px;
      transition: border-color 0.15s ease, background 0.15s ease;
    }
    .opt:hover { border-color: var(--brand); background: #f0f7fc; }
    .opt input { margin: 0; accent-color: var(--brand); }
    .actions {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
    }
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      height: 42px;
      padding: 0 18px;
      border-radius: 12px;
      border: 1px solid #cbd9e6;
      background: #ffffff;
      color: var(--ink);
      font-size: 13.5px;
      font-weight: 700;
      text-decoration: none;
      cursor: pointer;
    }
    .btn-primary {
      background: var(--brand);
      border-color: var(--brand);
      color: #ffffff;
    }
    .btn-primary:hover { background: var(--brand-hover); }
    .admin-link {
      font-size: 12px;
      color: var(--muted);
      text-decoration: none;
    }
    .admin-link:hover { color: var(--brand); text-decoration: underline; }
    .unlocked-box {
      padding: 16px;
      border-radius: 16px;
      background: var(--ok-bg);
      border: 1px solid #b9e2cd;
      color: var(--ok-ink);
      margin-bottom: 16px;
    }
  </style>
</head>
<body>
  <main class="card">
    <div class="top">
      <div>
        <div class="kicker">Nim Misère · Laboratório Clínico</div>
        <h1>Labnim</h1>
      </div>
      <span class="badge">Nível Iniciante · 3 pilhas (máx. 4)</span>
    </div>

    <p class="subtitle">
      Responda corretamente a <strong>uma pergunta</strong> para liberar a partida. No Nim Misère, quem retira a última peça perde.
    </p>

    <?php if ($feedback !== ''): ?>
      <div class="feedback <?= $feedbackTipo === 'ok' ? 'ok' : 'erro' ?>">
        <?= htmlspecialchars($feedback, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <?php if ($liberado): ?>
      <div class="unlocked-box">
        <strong>Acesso liberado, <?= htmlspecialchars($nomeSalvo ?: 'Jogador', ENT_QUOTES, 'UTF-8') ?>!</strong><br>
        Você acertou a questão de credenciamento e já pode jogar no cenário mais simples.
      </div>
      <div class="actions">
        <a href="jogo.php" class="btn btn-primary">Entrar no Jogo →</a>
        <a href="index.php?nova_pergunta=1" class="btn">Nova pergunta</a>
      </div>
    <?php else: ?>
      <form method="post" action="index.php">
        <input type="hidden" name="acao" value="responder_credenciamento" />

        <div class="field">
          <label for="jogador">Seu nome</label>
          <input type="text" id="jogador" name="jogador" maxlength="80" placeholder="Digite seu nome" value="<?= htmlspecialchars($nomeSalvo, ENT_QUOTES, 'UTF-8') ?>" required />
        </div>

        <div class="question-box">
          <div class="kicker">Área: <?= htmlspecialchars($areaLabel, ENT_QUOTES, 'UTF-8') ?></div>
          <div class="question-text"><?= htmlspecialchars($pergunta['enunciado'], ENT_QUOTES, 'UTF-8') ?></div>
          <div class="options">
            <?php foreach (['A' => 'alternativa_a', 'B' => 'alternativa_b', 'C' => 'alternativa_c', 'D' => 'alternativa_d'] as $letra => $campo): ?>
              <label class="opt">
                <input type="radio" name="alternativa" value="<?= $letra ?>" required />
                <span><strong><?= $letra ?>)</strong> <?= htmlspecialchars($pergunta[$campo], ENT_QUOTES, 'UTF-8') ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="actions">
          <button type="submit" class="btn btn-primary">Validar e liberar partida →</button>
          <a href="../admin/index.php" class="admin-link">Área do Admin</a>
        </div>
      </form>
    <?php endif; ?>
  </main>
</body>
</html>
