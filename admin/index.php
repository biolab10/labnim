<?php
ob_start();
session_start();
date_default_timezone_set('America/Recife');

// Conexão com o banco (fornece $conexao mysqli)
@include_once __DIR__ . '/../includes/conexao.php';
$dbPronto = (isset($conexao) && ($conexao instanceof mysqli) && !$conexao->connect_errno);
if ($dbPronto) {
    @$conexao->set_charset('utf8mb4');
}

$areasNomes = [
    'laboratorio'   => 'Laboratório',
    'bioquimica'    => 'Bioquímica',
    'cq'            => 'Controle de Qualidade (CQ)',
    'hematologia'   => 'Hematologia',
    'bacteriologia' => 'Bacteriologia',
    'pre_analitico' => 'Pré-analítico',
];

$msg = '';
$msgTipo = '';

// Logout
if (isset($_GET['sair'])) {
    unset($_SESSION['labnim_admin_id'], $_SESSION['labnim_admin_nome']);
    header('Location: index.php');
    exit;
}

// Verifica se já existe algum administrador cadastrado
$temAdmin = false;
if ($dbPronto) {
    if ($resAdm = @$conexao->query("SELECT COUNT(*) AS total FROM admins")) {
        $rowAdm = $resAdm->fetch_assoc();
        $temAdmin = ((int)($rowAdm['total'] ?? 0) > 0);
    }
}

// Primeiro acesso: criar administrador inicial
if ($dbPronto && !$temAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar_admin_inicial') {
    $nomeAdm = trim(mb_substr($_POST['nome'] ?? 'Administrador', 0, 100, 'UTF-8')) ?: 'Administrador';
    $userAdm = trim(mb_substr($_POST['usuario'] ?? '', 0, 50, 'UTF-8'));
    $passAdm = (string)($_POST['senha'] ?? '');

    if ($userAdm === '' || strlen($passAdm) < 6) {
        $msg = 'Informe um usuário e uma senha com pelo menos 6 caracteres.';
        $msgTipo = 'erro';
    } else {
        $hash = password_hash($passAdm, PASSWORD_DEFAULT);
        $stmt = $conexao->prepare("INSERT INTO admins (usuario, senha_hash, nome) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $userAdm, $hash, $nomeAdm);
        if ($stmt->execute()) {
            $_SESSION['labnim_admin_id'] = (int)$stmt->insert_id;
            $_SESSION['labnim_admin_nome'] = $nomeAdm;
            $temAdmin = true;
            $msg = 'Administrador inicial criado com sucesso!';
            $msgTipo = 'ok';
        } else {
            $msg = 'Não foi possível criar o administrador.';
            $msgTipo = 'erro';
        }
        $stmt->close();
    }
}

// Login do Admin
if ($dbPronto && $temAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'login') {
    $userAdm = trim($_POST['usuario'] ?? '');
    $passAdm = (string)($_POST['senha'] ?? '');
    $stmt = $conexao->prepare("SELECT id, nome, senha_hash FROM admins WHERE usuario = ? LIMIT 1");
    $stmt->bind_param('s', $userAdm);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        if (password_verify($passAdm, $row['senha_hash'])) {
            $_SESSION['labnim_admin_id'] = (int)$row['id'];
            $_SESSION['labnim_admin_nome'] = $row['nome'];
        } else {
            $msg = 'Usuário ou senha inválidos.';
            $msgTipo = 'erro';
        }
    } else {
        $msg = 'Usuário ou senha inválidos.';
        $msgTipo = 'erro';
    }
    $stmt->close();
}

$logado = !empty($_SESSION['labnim_admin_id']);

// Ações autenticadas do Admin
if ($dbPronto && $logado && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar_pergunta') {
        $id = (int)($_POST['id'] ?? 0);
        $area = $_POST['area'] ?? 'laboratorio';
        if (!array_key_exists($area, $areasNomes)) $area = 'laboratorio';
        $nivelId = !empty($_POST['nivel_id']) ? (int)$_POST['nivel_id'] : null;
        $enunciado = trim($_POST['enunciado'] ?? '');
        $altA = trim($_POST['alternativa_a'] ?? '');
        $altB = trim($_POST['alternativa_b'] ?? '');
        $altC = trim($_POST['alternativa_c'] ?? '');
        $altD = trim($_POST['alternativa_d'] ?? '');
        $correta = strtoupper(trim($_POST['correta'] ?? 'A'));
        if (!in_array($correta, ['A', 'B', 'C', 'D'], true)) $correta = 'A';
        $explicacao = trim(mb_substr($_POST['explicacao'] ?? '', 0, 255, 'UTF-8'));
        $ativo = isset($_POST['ativo']) ? 1 : 0;

        if ($enunciado === '' || $altA === '' || $altB === '' || $altC === '' || $altD === '') {
            $msg = 'Preencha o enunciado e as 4 alternativas.';
            $msgTipo = 'erro';
        } elseif ($id > 0) {
            $stmt = $conexao->prepare("
                UPDATE perguntas
                SET area=?, nivel_id=?, enunciado=?, alternativa_a=?, alternativa_b=?, alternativa_c=?, alternativa_d=?, correta=?, explicacao=?, ativo=?
                WHERE id=?
            ");
            $stmt->bind_param('sisssssssii', $area, $nivelId, $enunciado, $altA, $altB, $altC, $altD, $correta, $explicacao, $ativo, $id);
            $stmt->execute();
            $stmt->close();
            $msg = 'Pergunta atualizada!';
            $msgTipo = 'ok';
        } else {
            $stmt = $conexao->prepare("
                INSERT INTO perguntas (area, nivel_id, enunciado, alternativa_a, alternativa_b, alternativa_c, alternativa_d, correta, explicacao, ativo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('sisssssssi', $area, $nivelId, $enunciado, $altA, $altB, $altC, $altD, $correta, $explicacao, $ativo);
            $stmt->execute();
            $stmt->close();
            $msg = 'Pergunta cadastrada!';
            $msgTipo = 'ok';
        }
    }

    if ($acao === 'excluir_pergunta') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conexao->prepare("DELETE FROM perguntas WHERE id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            $msg = 'Pergunta excluída.';
            $msgTipo = 'ok';
        }
    }

    if ($acao === 'salvar_nivel') {
        $id = (int)($_POST['id'] ?? 0);
        $nome = trim(mb_substr($_POST['nome'] ?? '', 0, 60, 'UTF-8'));
        $descricao = trim(mb_substr($_POST['descricao'] ?? '', 0, 255, 'UTF-8'));
        $qtdPilhas = max(3, min(6, (int)($_POST['qtd_pilhas'] ?? 3)));
        $maxPilha = max(1, min(15, (int)($_POST['max_por_pilha'] ?? 4)));
        $ativo = isset($_POST['ativo']) ? 1 : 0;

        if ($nome === '') {
            $msg = 'Informe o nome do nível.';
            $msgTipo = 'erro';
        } elseif ($id > 0) {
            $stmt = $conexao->prepare("UPDATE niveis SET nome=?, descricao=?, qtd_pilhas=?, max_por_pilha=?, ativo=? WHERE id=?");
            $stmt->bind_param('ssiiii', $nome, $descricao, $qtdPilhas, $maxPilha, $ativo, $id);
            $stmt->execute();
            $stmt->close();
            $msg = 'Nível atualizado!';
            $msgTipo = 'ok';
        } else {
            $stmt = $conexao->prepare("INSERT INTO niveis (nome, descricao, qtd_pilhas, max_por_pilha, ativo) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param('ssiii', $nome, $descricao, $qtdPilhas, $maxPilha, $ativo);
            $stmt->execute();
            $stmt->close();
            $msg = 'Nível criado!';
            $msgTipo = 'ok';
        }
    }
}

$niveis = [];
$perguntas = [];
$perguntaEdicao = null;

if ($dbPronto && $logado) {
    if ($resN = $conexao->query("SELECT * FROM niveis ORDER BY id ASC")) {
        while ($r = $resN->fetch_assoc()) $niveis[] = $r;
    }
    if ($resP = $conexao->query("SELECT * FROM perguntas ORDER BY id DESC")) {
        while ($r = $resP->fetch_assoc()) $perguntas[] = $r;
    }
    if (isset($_GET['editar'])) {
        $editId = (int)$_GET['editar'];
        foreach ($perguntas as $p) {
            if ((int)$p['id'] === $editId) {
                $perguntaEdicao = $p;
                break;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Labnim · Painel Admin</title>
  <style>
    :root {
      --bg: #f2f7fb;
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
      margin: 0; padding: 18px 14px;
      font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
      background: linear-gradient(145deg, #f5f9fc 0%, #e4edf5 100%);
      color: var(--ink); min-height: 100vh;
    }
    .wrap { max-width: 1080px; margin: 0 auto; display: grid; gap: 14px; }
    .card {
      background: var(--surface); border: 1px solid var(--line);
      border-radius: 18px; padding: 18px 20px;
      box-shadow: 0 8px 22px rgba(32, 52, 68, 0.06);
    }
    .head {
      display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
      padding-bottom: 12px; border-bottom: 1px solid var(--line); margin-bottom: 14px;
    }
    .kicker { font-size: 9.5px; font-weight: 800; letter-spacing: 0.9px; text-transform: uppercase; color: var(--brand); }
    h1 { margin: 2px 0 0; font-size: 20px; }
    h2 { margin: 0 0 10px; font-size: 16px; }
    .msg { padding: 10px 12px; border-radius: 10px; font-size: 13px; font-weight: 600; margin-bottom: 12px; }
    .msg.ok { background: var(--ok-bg); color: var(--ok-ink); border: 1px solid #b9e2cd; }
    .msg.erro { background: var(--err-bg); color: var(--err-ink); border: 1px solid #f0c2c2; }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 10px; }
    .field label { font-size: 10.5px; font-weight: 800; color: var(--muted); text-transform: uppercase; letter-spacing: 0.5px; }
    .field input, .field select, .field textarea {
      border: 1px solid #cbd9e6; border-radius: 10px; padding: 8px 10px;
      font-size: 13.5px; font-family: inherit; color: var(--ink); background: #f8fbfe;
    }
    .field textarea { min-height: 70px; resize: vertical; }
    .btn {
      display: inline-flex; align-items: center; justify-content: center;
      height: 36px; padding: 0 14px; border-radius: 10px;
      border: 1px solid #cbd9e6; background: #fff; color: var(--ink);
      font-size: 12.5px; font-weight: 700; text-decoration: none; cursor: pointer;
    }
    .btn-primary { background: var(--brand); border-color: var(--brand); color: #fff; }
    .btn-primary:hover { background: var(--brand-hover); }
    .btn-danger { background: #fdf0ef; border-color: #eababa; color: #9c3d3d; }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    th, td { text-align: left; padding: 9px 8px; border-bottom: 1px solid #e6eef4; vertical-align: top; }
    th { font-size: 10.5px; text-transform: uppercase; color: var(--muted); letter-spacing: 0.5px; }
    .pill {
      display: inline-block; padding: 2px 8px; border-radius: 999px;
      font-size: 10.5px; font-weight: 700; background: #e8f2f9; color: var(--brand);
    }
    @media (max-width: 720px) { .grid-2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="wrap">
    <?php if (!$dbPronto): ?>
      <section class="card">
        <div class="kicker">Labnim · Painel Admin</div>
        <h1>Banco de dados não conectado</h1>
        <p style="font-size:13.5px; color:var(--muted);">
          Copie <code>includes/conexao_exemplo.php</code> para <code>includes/conexao.php</code>, preencha os dados do seu MySQL e importe <code>database/schema.sql</code> para habilitar o painel administrativo.
        </p>
        <a href="../public/index.php" class="btn">← Voltar ao jogo</a>
      </section>

    <?php elseif (!$logado): ?>
      <section class="card" style="max-width:440px; width:100%; margin:40px auto;">
        <div class="kicker">Acesso Exclusivo · Labnim</div>
        <h1><?= $temAdmin ? 'Login do Administrador' : 'Criar Administrador Inicial' ?></h1>
        <?php if ($msg): ?>
          <div class="msg <?= $msgTipo ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <form method="post">
          <input type="hidden" name="acao" value="<?= $temAdmin ? 'login' : 'criar_admin_inicial' ?>" />
          <?php if (!$temAdmin): ?>
            <div class="field">
              <label>Nome</label>
              <input type="text" name="nome" maxlength="100" required />
            </div>
          <?php endif; ?>
          <div class="field">
            <label>Usuário</label>
            <input type="text" name="usuario" maxlength="50" required />
          </div>
          <div class="field">
            <label>Senha</label>
            <input type="password" name="senha" required />
          </div>
          <div style="display:flex; gap:8px; justify-content:space-between; align-items:center; margin-top:12px;">
            <button type="submit" class="btn btn-primary"><?= $temAdmin ? 'Entrar' : 'Cadastrar e entrar' ?></button>
            <a href="../public/index.php" class="btn">Voltar ao jogo</a>
          </div>
        </form>
      </section>

    <?php else: ?>
      <section class="card">
        <div class="head">
          <div>
            <div class="kicker">Painel Administrativo · Labnim</div>
            <h1>Olá, <?= htmlspecialchars($_SESSION['labnim_admin_nome'] ?? 'Admin', ENT_QUOTES, 'UTF-8') ?></h1>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="../public/index.php" class="btn">Ver jogo</a>
            <a href="index.php?sair=1" class="btn btn-danger">Sair</a>
          </div>
        </div>
        <?php if ($msg): ?>
          <div class="msg <?= $msgTipo ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <h2><?= $perguntaEdicao ? 'Editar pergunta #' . (int)$perguntaEdicao['id'] : 'Nova pergunta' ?></h2>
        <form method="post">
          <input type="hidden" name="acao" value="salvar_pergunta" />
          <input type="hidden" name="id" value="<?= (int)($perguntaEdicao['id'] ?? 0) ?>" />
          <div class="grid-2">
            <div class="field">
              <label>Área</label>
              <select name="area" required>
                <?php foreach ($areasNomes as $chave => $label): ?>
                  <option value="<?= $chave ?>" <?= (($perguntaEdicao['area'] ?? '') === $chave) ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label>Nível</label>
              <select name="nivel_id">
                <option value="">Todos os níveis</option>
                <?php foreach ($niveis as $nv): ?>
                  <option value="<?= (int)$nv['id'] ?>" <?= ((int)($perguntaEdicao['nivel_id'] ?? 0) === (int)$nv['id']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($nv['nome'], ENT_QUOTES, 'UTF-8') ?> (<?= (int)$nv['qtd_pilhas'] ?> pilhas · máx. <?= (int)$nv['max_por_pilha'] ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="field">
            <label>Enunciado</label>
            <textarea name="enunciado" required><?= htmlspecialchars($perguntaEdicao['enunciado'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
          </div>

          <div class="grid-2">
            <div class="field">
              <label>Alternativa A</label>
              <input type="text" name="alternativa_a" value="<?= htmlspecialchars($perguntaEdicao['alternativa_a'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required />
            </div>
            <div class="field">
              <label>Alternativa B</label>
              <input type="text" name="alternativa_b" value="<?= htmlspecialchars($perguntaEdicao['alternativa_b'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required />
            </div>
            <div class="field">
              <label>Alternativa C</label>
              <input type="text" name="alternativa_c" value="<?= htmlspecialchars($perguntaEdicao['alternativa_c'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required />
            </div>
            <div class="field">
              <label>Alternativa D</label>
              <input type="text" name="alternativa_d" value="<?= htmlspecialchars($perguntaEdicao['alternativa_d'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required />
            </div>
          </div>

          <div class="grid-2">
            <div class="field">
              <label>Resposta correta</label>
              <select name="correta" required>
                <?php foreach (['A','B','C','D'] as $lt): ?>
                  <option value="<?= $lt ?>" <?= (($perguntaEdicao['correta'] ?? 'A') === $lt) ? 'selected' : '' ?>><?= $lt ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label>Explicação curta (exibida se errar)</label>
              <input type="text" name="explicacao" maxlength="255" value="<?= htmlspecialchars($perguntaEdicao['explicacao'] ?? '', ENT_QUOTES, 'UTF-8') ?>" />
            </div>
          </div>

          <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-top:6px;">
            <label style="font-size:13px; display:flex; align-items:center; gap:6px;">
              <input type="checkbox" name="ativo" <?= (!isset($perguntaEdicao['ativo']) || (int)$perguntaEdicao['ativo'] === 1) ? 'checked' : '' ?> />
              Pergunta ativa
            </label>
            <button type="submit" class="btn btn-primary"><?= $perguntaEdicao ? 'Salvar alterações' : 'Cadastrar pergunta' ?></button>
            <?php if ($perguntaEdicao): ?>
              <a href="index.php" class="btn">Cancelar edição</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <section class="card">
        <h2>Perguntas cadastradas (<?= count($perguntas) ?>)</h2>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>ID</th>
                <th>Área</th>
                <th>Enunciado</th>
                <th>Correta</th>
                <th>Status</th>
                <th>Ações</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($perguntas)): ?>
                <tr><td colspan="6" style="color:var(--muted);">Nenhuma pergunta cadastrada ainda.</td></tr>
              <?php else: ?>
                <?php foreach ($perguntas as $p): ?>
                  <tr>
                    <td>#<?= (int)$p['id'] ?></td>
                    <td><span class="pill"><?= htmlspecialchars($areasNomes[$p['area']] ?? $p['area'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td><?= htmlspecialchars($p['enunciado'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><strong><?= htmlspecialchars($p['correta'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <td><?= (int)$p['ativo'] === 1 ? 'Ativa' : 'Inativa' ?></td>
                    <td style="white-space:nowrap;">
                      <a href="index.php?editar=<?= (int)$p['id'] ?>" class="btn" style="height:28px; font-size:11px;">Editar</a>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Excluir esta pergunta?');">
                        <input type="hidden" name="acao" value="excluir_pergunta" />
                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>" />
                        <button type="submit" class="btn btn-danger" style="height:28px; font-size:11px;">Excluir</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="card">
        <h2>Níveis e cenários</h2>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Nome</th>
                <th>Pilhas</th>
                <th>Máx. / pilha</th>
                <th>Descrição</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($niveis as $nv): ?>
                <tr>
                  <td><strong><?= htmlspecialchars($nv['nome'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                  <td><?= (int)$nv['qtd_pilhas'] ?></td>
                  <td><?= (int)$nv['max_por_pilha'] ?></td>
                  <td><?= htmlspecialchars($nv['descricao'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>
  </div>
</body>
</html>
