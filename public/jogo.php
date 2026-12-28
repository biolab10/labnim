<?php
ob_start();
session_start();
date_default_timezone_set('America/Recife');

// Conexão com o banco (fornece $conexao mysqli)
@include_once __DIR__ . '/../includes/conexao.php';
$dbPronto = (isset($conexao) && ($conexao instanceof mysqli) && !$conexao->connect_errno);

// Exige credenciamento prévio quando acessado diretamente
if (empty($_SESSION['labnim_liberado'])) {
    header('Location: index.php');
    exit;
}

if ($dbPronto) {
    @$conexao->set_charset('utf8mb4');
    try {
        $conexao->query("CREATE TABLE IF NOT EXISTS nim_salas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            codigo CHAR(6) NOT NULL UNIQUE,
            estado_json LONGTEXT NOT NULL,
            token1 CHAR(64) NOT NULL,
            token2 CHAR(64) DEFAULT NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_nim_atualizado (atualizado_em)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conexao->query("DELETE FROM nim_salas WHERE atualizado_em < (NOW() - INTERVAL 12 HOUR)");
    } catch (Throwable $e) {}
}

function gruposConfigPorQuantidade(int $qtdPilhas, int $maxPorPilha = 4): array {
    $qtd = max(3, min(6, $qtdPilhas));
    $maxP = max(1, min(15, $maxPorPilha));

    $catalogo = [
        ['key' => 'azul',    'nome' => 'Vírus',    'padrao3' => 2],
        ['key' => 'verde',   'nome' => 'Bactéria', 'padrao3' => 3],
        ['key' => 'coral',   'nome' => 'Alvo PMN', 'padrao3' => 4],
        ['key' => 'ambar',   'nome' => 'Complexo', 'padrao3' => 3],
        ['key' => 'violeta', 'nome' => 'Esporo',   'padrao3' => 3],
        ['key' => 'ciano',   'nome' => 'Cilindro', 'padrao3' => 2],
    ];

    $selecionados = array_slice($catalogo, 0, $qtd);
    $resultado = [];

    foreach ($selecionados as $grp) {
        if ($qtd === 3 && $maxP === 4) {
            $q = (int)$grp['padrao3']; // Cenário mais simples: 2, 3, 4
        } elseif ($qtd === 3 && $maxP < 4) {
            $q = min($maxP, (int)$grp['padrao3']);
        } else {
            $minVal = min(1, $maxP);
            $q = random_int($minVal, $maxP);
        }
        $resultado[] = [
            'key'  => $grp['key'],
            'nome' => $grp['nome'],
            'qtd'  => max(1, min(15, $q)),
        ];
    }

    return $resultado;
}

function gerarPecasEmbaralhadas(int $qtdPilhas, int $maxPorPilha = 4): array {
    $selecionados = gruposConfigPorQuantidade($qtdPilhas, $maxPorPilha);
    $pecas = [];
    $id = 1;
    foreach ($selecionados as $grp) {
        for ($i = 0; $i < (int)$grp['qtd']; $i++) {
            $pecas[] = ['id' => $id++, 'color' => $grp['key'], 'empty' => false];
        }
    }
    shuffle($pecas);
    return $pecas;
}

function obterOuCriarJogador(mysqli $conexao, string $nome): int {
    $nomeLimpo = trim(mb_substr($nome, 0, 80, 'UTF-8'));
    if ($nomeLimpo === '') $nomeLimpo = 'Visitante';

    $stmtBusca = $conexao->prepare("SELECT id FROM jogadores WHERE nome = ? LIMIT 1");
    $stmtBusca->bind_param("s", $nomeLimpo);
    $stmtBusca->execute();
    $res = $stmtBusca->get_result();
    if ($row = $res->fetch_assoc()) {
        $id = (int)$row['id'];
        $stmtBusca->close();
        return $id;
    }
    $stmtBusca->close();

    $stmtIns = $conexao->prepare("INSERT INTO jogadores (nome) VALUES (?)");
    $stmtIns->bind_param("s", $nomeLimpo);
    $stmtIns->execute();
    $novoId = (int)$conexao->insert_id;
    $stmtIns->close();
    return $novoId;
}

function buscarRankings(mysqli $conexao): array {
    $topPorVitorias = [];
    $sqlTopVitorias = "
        SELECT id, nome, vitorias, derrotas, (vitorias + derrotas) AS total_jogos,
            CASE WHEN (vitorias + derrotas) > 0 THEN ROUND((vitorias / (vitorias + derrotas)) * 100, 2) ELSE 0.00 END AS pct_vitorias,
            melhor_turnos
        FROM jogadores
        WHERE vitorias > 0
        ORDER BY vitorias DESC, pct_vitorias DESC, COALESCE(melhor_turnos, 255) ASC
        LIMIT 3
    ";
    if ($stmt = $conexao->prepare($sqlTopVitorias)) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $topPorVitorias[] = $row;
        $stmt->close();
    }

    $topPorPercentual = [];
    $sqlTopPercentual = "
        SELECT id, nome, vitorias, derrotas, (vitorias + derrotas) AS total_jogos,
            ROUND((vitorias / (vitorias + derrotas)) * 100, 2) AS pct_vitorias,
            melhor_turnos
        FROM jogadores
        WHERE (vitorias + derrotas) > 0 AND vitorias > 0
        ORDER BY pct_vitorias DESC, vitorias DESC, COALESCE(melhor_turnos, 255) ASC
        LIMIT 3
    ";
    if ($stmt = $conexao->prepare($sqlTopPercentual)) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $topPorPercentual[] = $row;
        $stmt->close();
    }

    return ['vitorias' => $topPorVitorias, 'percentual' => $topPorPercentual];
}

function registrarResultadoPartida(
    mysqli $conexao, int $jogadorId, string $iniciou, string $modo,
    string $vencedor, int $totalTurnos, int $duracaoSeg
): bool {
    $conexao->begin_transaction();
    try {
        $stmtPartida = $conexao->prepare("
            INSERT INTO partidas (jogador_id, iniciou, modo, vencedor, total_turnos, duracao_seg)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmtPartida->bind_param("isssii", $jogadorId, $iniciou, $modo, $vencedor, $totalTurnos, $duracaoSeg);
        $stmtPartida->execute();
        $stmtPartida->close();

        if ($vencedor === 'player') {
            $stmtJog = $conexao->prepare("
                UPDATE jogadores SET
                    vitorias = vitorias + 1,
                    melhor_turnos = CASE WHEN melhor_turnos IS NULL OR ? < melhor_turnos THEN ? ELSE melhor_turnos END,
                    melhor_tempo_seg = CASE WHEN melhor_tempo_seg IS NULL OR ? < melhor_tempo_seg THEN ? ELSE melhor_tempo_seg END
                WHERE id = ?
            ");
            $stmtJog->bind_param("iiiii", $totalTurnos, $totalTurnos, $duracaoSeg, $duracaoSeg, $jogadorId);
        } else {
            $stmtJog = $conexao->prepare("UPDATE jogadores SET derrotas = derrotas + 1 WHERE id = ?");
            $stmtJog->bind_param("i", $jogadorId);
        }
        $stmtJog->execute();
        $stmtJog->close();

        $conexao->commit();
        return true;
    } catch (Throwable $e) {
        $conexao->rollback();
        return false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    $acao = $_POST['acao'];

    if ($acao === 'nova_partida') {
        $_SESSION['labnim_inicio'] = time();
        echo json_encode(['ok' => true]);
        exit;
    }

    if (!$dbPronto) {
        echo json_encode(['ok' => false, 'erro' => 'Banco indisponível.']);
        exit;
    }

    if ($acao === 'salvar_resultado') {
        $nomeJogador = trim($_POST['jogador'] ?? '') ?: ($_SESSION['labnim_jogador'] ?? 'Visitante');
        $iniciou     = ($_POST['iniciou'] ?? 'player') === 'ai' ? 'ai' : 'player';
        $modo        = ($_POST['modo'] ?? 'coach') === 'challenge' ? 'challenge' : 'coach';
        $vencedor    = ($_POST['vencedor'] ?? 'ai') === 'player' ? 'player' : 'ai';
        $totalTurnos = max(1, min(120, (int)($_POST['turnos'] ?? 1)));
        $duracaoSeg  = isset($_SESSION['labnim_inicio']) ? max(1, time() - (int)$_SESSION['labnim_inicio']) : 0;
        $_SESSION['labnim_jogador'] = $nomeJogador;

        try {
            $jogadorId = obterOuCriarJogador($conexao, $nomeJogador);
            $salvou = registrarResultadoPartida($conexao, $jogadorId, $iniciou, $modo, $vencedor, $totalTurnos, $duracaoSeg);
            echo json_encode(['ok' => $salvou, 'rankings' => buscarRankings($conexao), 'duracao' => $duracaoSeg]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'erro' => 'Falha ao salvar.']);
        }
        exit;
    }

    if ($acao === 'buscar_rankings') {
        echo json_encode(['ok' => true, 'rankings' => buscarRankings($conexao)]);
        exit;
    }

    if ($acao === 'rede_criar') {
        try {
            $nome       = trim(mb_substr($_POST['nome'] ?? 'Jogador 1', 0, 80, 'UTF-8')) ?: 'Jogador 1';
            $codigo     = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
            $token      = bin2hex(random_bytes(32));
            $cenario    = preg_replace('/[^a-z0-9_]/', '', strtolower($_POST['cenario'] ?? 'laboratorio'));
            $qtdPilhas  = max(3, min(6, (int)($_POST['pilhas'] ?? 3)));
            $maxPorPilha = max(1, min(15, (int)($_POST['max_pilha'] ?? 4)));
            $estado     = [
                'status' => 'aguardando',
                'cenario' => $cenario,
                'pilhas' => $qtdPilhas,
                'max_pilha' => $maxPorPilha,
                'jogadores' => [$nome, null],
                'pecas' => [],
                'turno' => 0,
                'gameOver' => false,
                'vencedor' => null,
                'jogadas' => 0,
                'mensagem' => 'Aguardando o segundo jogador.'
            ];
            $stmt = $conexao->prepare("INSERT INTO nim_salas (codigo, estado_json, token1) VALUES (?, ?, ?)");
            $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
            $stmt->bind_param('sss', $codigo, $json, $token);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['ok' => true, 'codigo' => $codigo, 'token' => $token, 'estado' => $estado]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'erro' => 'Não foi possível criar a sala.']);
        }
        exit;
    }

    if ($acao === 'rede_entrar') {
        $codigo = strtoupper(preg_replace('/[^A-Z0-9]/', '', $_POST['codigo'] ?? ''));
        $nome   = trim(mb_substr($_POST['nome'] ?? 'Jogador 2', 0, 80, 'UTF-8')) ?: 'Jogador 2';
        try {
            $conexao->begin_transaction();
            $stmt = $conexao->prepare("SELECT id, estado_json, token2 FROM nim_salas WHERE codigo=? FOR UPDATE");
            $stmt->bind_param('s', $codigo);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row || !empty($row['token2'])) {
                $conexao->rollback();
                echo json_encode(['ok' => false, 'erro' => 'Sala indisponível.']);
                exit;
            }
            $token = bin2hex(random_bytes(32));
            $estado = json_decode($row['estado_json'], true) ?: [];
            $qtdPilhas = max(3, min(6, (int)($estado['pilhas'] ?? 3)));
            $maxPorPilha = max(1, min(15, (int)($estado['max_pilha'] ?? 4)));
            $estado['pilhas'] = $qtdPilhas;
            $estado['max_pilha'] = $maxPorPilha;
            $estado['jogadores'][1] = $nome;
            $estado['status'] = 'pronta';
            $estado['mensagem'] = 'Partida pronta. Jogador 1 começa.';
            $estado['pecas'] = gerarPecasEmbaralhadas($qtdPilhas, $maxPorPilha);
            $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
            $up = $conexao->prepare("UPDATE nim_salas SET token2=?, estado_json=? WHERE id=?");
            $up->bind_param('ssi', $token, $json, $row['id']);
            $up->execute();
            $up->close();
            $conexao->commit();
            echo json_encode(['ok' => true, 'codigo' => $codigo, 'token' => $token, 'estado' => $estado]);
        } catch (Throwable $e) {
            try { $conexao->rollback(); } catch (Throwable $x) {}
            echo json_encode(['ok' => false, 'erro' => 'Falha ao entrar.']);
        }
        exit;
    }

    if ($acao === 'rede_estado' || $acao === 'rede_jogada' || $acao === 'rede_nova') {
        $codigo = strtoupper(preg_replace('/[^A-Z0-9]/', '', $_POST['codigo'] ?? ''));
        $token  = $_POST['token'] ?? '';
        try {
            $conexao->begin_transaction();
            $stmt = $conexao->prepare("SELECT id, estado_json, token1, token2 FROM nim_salas WHERE codigo=? FOR UPDATE");
            $stmt->bind_param('s', $codigo);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row || (!hash_equals($row['token1'], $token) && !hash_equals((string)$row['token2'], $token))) {
                $conexao->rollback();
                echo json_encode(['ok' => false, 'erro' => 'Acesso inválido.']);
                exit;
            }
            $lado = hash_equals($row['token1'], $token) ? 0 : 1;
            $estado = json_decode($row['estado_json'], true) ?: [];
            $qtdPilhas = max(3, min(6, (int)($estado['pilhas'] ?? 3)));
            $maxPorPilha = max(1, min(15, (int)($estado['max_pilha'] ?? 4)));
            $estado['pilhas'] = $qtdPilhas;
            $estado['max_pilha'] = $maxPorPilha;

            if ($acao === 'rede_jogada') {
                if (($estado['status'] ?? '') !== 'pronta' || !empty($estado['gameOver']) || (int)$estado['turno'] !== $lado) {
                    $conexao->rollback();
                    echo json_encode(['ok' => false, 'erro' => 'Aguarde sua vez.']);
                    exit;
                }
                $cor = $_POST['cor'] ?? '';
                $q = max(1, min(90, (int)($_POST['quantidade'] ?? 1)));
                $removidos = 0;
                foreach ($estado['pecas'] as &$peca) {
                    if (empty($peca['empty']) && $peca['color'] === $cor && $removidos < $q) {
                        $peca['empty'] = true;
                        $removidos++;
                    }
                }
                unset($peca);
                if ($removidos !== $q) {
                    $conexao->rollback();
                    echo json_encode(['ok' => false, 'erro' => 'Jogada inválida.']);
                    exit;
                }
                $estado['jogadas']++;
                $restantes = 0;
                foreach ($estado['pecas'] as $pc) if (empty($pc['empty'])) $restantes++;
                if ($restantes === 0) {
                    $estado['gameOver'] = true;
                    $estado['vencedor'] = 1 - $lado;
                    $estado['status'] = 'encerrada';
                    $estado['mensagem'] = $estado['jogadores'][1 - $lado] . ' venceu!';
                } else {
                    $estado['turno'] = 1 - $lado;
                    $estado['mensagem'] = 'Vez de ' . $estado['jogadores'][$estado['turno']] . '.';
                }
            }
            if ($acao === 'rede_nova' && ($estado['status'] ?? '') === 'pronta') {
                $novaQtd = isset($_POST['pilhas']) ? max(3, min(6, (int)$_POST['pilhas'])) : $qtdPilhas;
                $novoMax = isset($_POST['max_pilha']) ? max(1, min(15, (int)$_POST['max_pilha'])) : $maxPorPilha;
                $estado['pilhas'] = $novaQtd;
                $estado['max_pilha'] = $novoMax;
                $estado['pecas'] = gerarPecasEmbaralhadas($novaQtd, $novoMax);
                $estado['turno'] = 0;
                $estado['gameOver'] = false;
                $estado['vencedor'] = null;
                $estado['jogadas'] = 0;
                $estado['status'] = 'pronta';
                $estado['mensagem'] = 'Nova partida. ' . $estado['jogadores'][0] . ' começa.';
            }
            $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
            if ($acao !== 'rede_estado') {
                $up = $conexao->prepare("UPDATE nim_salas SET estado_json=? WHERE id=?");
                $up->bind_param('si', $json, $row['id']);
                $up->execute();
                $up->close();
            }
            $conexao->commit();
            echo json_encode(['ok' => true, 'estado' => $estado, 'lado' => $lado]);
        } catch (Throwable $e) {
            try { $conexao->rollback(); } catch (Throwable $x) {}
            echo json_encode(['ok' => false, 'erro' => 'Falha na sala.']);
        }
        exit;
    }
}

$rankingsIniciais = ['vitorias' => [], 'percentual' => []];
$listaNomes = [];
if ($dbPronto) {
    try {
        $rankingsIniciais = buscarRankings($conexao);
        $resNomes = $conexao->query("SELECT nome FROM jogadores ORDER BY atualizado_em DESC LIMIT 50");
        if ($resNomes) while ($row = $resNomes->fetch_assoc()) $listaNomes[] = $row['nome'];
    } catch (Throwable $e) {}
}
$jogadorCredenciado = $_SESSION['labnim_jogador'] ?? 'Visitante';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Labnim · Nim Misère</title>
  <style>
    :root {
      --surface: #ffffff;
      --surface-soft: #f7fafc;
      --line: #dde6ee;
      --ink: #203444;
      --muted: #687c8c;
      --brand: #35759b;
      --brand-hover: #275e7f;
      --brand-soft: #e6f1f8;
      --ok-bg: #ebf7f1;
      --ok-ink: #297253;
      --warn-bg: #fdf0ef;
      --warn-ink: #9c3d3d;
    }
    * { box-sizing: border-box; }
    body.lab-split-body {
      margin: 0; min-height: 100vh; padding: 14px 16px;
      background: linear-gradient(145deg, #f2f7fb 0%, #e4edf5 100%);
      color: var(--ink); font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
    }
    .split-layout {
      max-width: 1320px; margin: 0 auto;
      display: grid; grid-template-columns: 356px minmax(0, 1fr);
      gap: 14px; align-items: start;
    }
    .panel-box {
      background: var(--surface); border: 1px solid var(--line);
      border-radius: 16px; padding: 13px 15px;
      box-shadow: 0 6px 18px rgba(32, 52, 68, 0.05);
    }
    .left-column, .right-column { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
    .brand-bar { display: flex; align-items: center; gap: 10px; padding-bottom: 10px; border-bottom: 1px solid var(--line); }
    .brand-badge {
      width: 38px; height: 38px; border-radius: 11px; display: grid; place-items: center;
      background: linear-gradient(145deg, #5293b8, #2d6687); color: #fff; font-weight: 800; font-size: 12px; flex: 0 0 auto;
    }
    .kicker { font-size: 8.5px; font-weight: 800; letter-spacing: 0.9px; text-transform: uppercase; color: var(--brand); }
    .brand-bar h1 { margin: 1px 0 0; font-size: 16px; line-height: 1.15; }
    .brand-bar p { margin: 2px 0 0; font-size: 10px; color: var(--muted); }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 10px; }
    .field { display: flex; flex-direction: column; gap: 3px; }
    .field.full { grid-column: 1 / -1; }
    .field span { font-size: 8px; font-weight: 800; letter-spacing: 0.7px; color: var(--muted); }
    .field input, .field select {
      height: 31px; border: 1px solid #d3dfe9; border-radius: 9px;
      background: var(--surface-soft); padding: 0 9px; font-size: 11px; color: var(--ink); font-family: inherit;
    }
    .pile-selector-row { grid-column: 1 / -1; margin-top: 2px; }
    .pile-pills { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; margin-top: 4px; }
    .pile-pill {
      height: 29px; border-radius: 9px; border: 1px solid #d3dfe9;
      background: var(--surface-soft); color: var(--ink); font-size: 10px; font-weight: 700;
      cursor: pointer; font-family: inherit;
    }
    .pile-pill.active { background: var(--brand); border-color: var(--brand); color: #fff; }
    .max-pile-box {
      grid-column: 1 / -1; padding: 7px 9px; border-radius: 10px;
      background: #f6f9fc; border: 1px solid #e1ebf2;
    }
    .max-pile-top {
      display: flex; justify-content: space-between; align-items: center;
      font-size: 8.5px; font-weight: 800; letter-spacing: 0.6px; color: var(--muted);
    }
    .max-pile-controls {
      display: grid; grid-template-columns: 1fr 56px; gap: 8px; align-items: center; margin-top: 5px;
    }
    .max-pile-controls input[type="number"] {
      height: 28px; border: 1px solid #d3dfe9; border-radius: 8px;
      background: #fff; padding: 0 6px; font-size: 11px; font-weight: 700; color: var(--ink); text-align: center;
    }
    .net-controls { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .btn {
      height: 30px; padding: 0 11px; border-radius: 9px; border: 1px solid #d3dfe9;
      background: #fff; color: var(--ink); font-size: 10px; font-weight: 700; font-family: inherit;
      cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 5px;
      text-decoration: none;
    }
    .btn:hover:not(:disabled) { background: #f1f6fa; }
    .btn:disabled { opacity: 0.45; cursor: not-allowed; }
    .btn-primary { background: var(--brand); border-color: var(--brand); color: #fff; }
    .btn-primary:hover:not(:disabled) { background: var(--brand-hover); }
    .sector-picker { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; margin-top: 8px; }
    .sector-btn {
      width: 100%; text-align: left; padding: 7px 9px; border-radius: 10px;
      border: 1px solid #dce6ee; background: var(--surface-soft); color: var(--ink); cursor: pointer;
    }
    .sector-btn.active { background: var(--brand-soft); border-color: #6ea2c0; box-shadow: inset 3px 0 0 var(--brand); }
    .sector-btn strong { display: block; font-size: 10px; }
    .sector-btn small { display: block; font-size: 8.5px; color: var(--muted); margin-top: 1px; }
    .arena-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
    .arena-head h2 { margin: 1px 0 1px; font-size: 15.5px; }
    .arena-head p { margin: 0; font-size: 10px; color: var(--muted); }
    .turn-pill {
      display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px;
      border-radius: 999px; background: var(--ok-bg); color: var(--ok-ink); font-size: 10px; font-weight: 700;
      border: 1px solid #c9e7d8;
    }
    .turn-dot { width: 7px; height: 7px; border-radius: 50%; background: #36946b; }
    .counts-row { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin: 9px 0 7px; }
    .color-badges { display: flex; gap: 6px; flex-wrap: wrap; }
    .c-badge { padding: 3.5px 9px; border-radius: 8px; font-size: 9.5px; font-weight: 700; }
    .c-badge.azul    { background: #e6f1f9; color: #276185; }
    .c-badge.verde   { background: #e6f4ec; color: #266d4c; }
    .c-badge.coral   { background: #fbeae8; color: #994740; }
    .c-badge.ambar   { background: #fdf3e2; color: #946317; }
    .c-badge.violeta { background: #f1ebfb; color: #614196; }
    .c-badge.ciano   { background: #e3f5f7; color: #1f6d78; }
    .battle-field {
      border: 1px solid #cad9e4; border-radius: 14px;
      background: radial-gradient(circle at 40% 45%, #ffffff 0%, #eff5f9 65%, #e1ebf3 100%);
      overflow: hidden;
    }
    .cinema-stage { position: relative; width: 100%; height: 320px; }
    .cinema-svg { width: 100%; height: 100%; display: block; }
    .hit-zones-layer { position: absolute; inset: 0; pointer-events: none; }
    .hit-target {
      position: absolute; width: 42px; height: 42px; margin-left: -21px; margin-top: -21px;
      border-radius: 50%; border: 0; background: transparent; cursor: pointer; pointer-events: auto; padding: 0;
    }
    .hit-target.locked { cursor: not-allowed; }
    .battle-caption {
      padding: 7px 12px; background: #ffffff; border-top: 1px solid #e2ebf1;
      font-size: 9.5px; color: #4a5f6f;
      display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;
    }
    .arena-toolbar {
      margin-top: 9px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;
    }
    .arena-footer { margin-top: 9px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; }
    .sel-text { font-size: 10px; color: var(--muted); font-weight: 600; }
    .arena-actions { display: flex; gap: 6px; flex-wrap: wrap; }
    .end-banner { margin-top: 9px; padding: 9px 12px; border-radius: 10px; font-size: 10.5px; font-weight: 700; display: none; }
    .end-banner.win { display: block; background: var(--ok-bg); color: var(--ok-ink); border: 1px solid #b5dec9; }
    .end-banner.lose { display: block; background: var(--warn-bg); color: var(--warn-ink); border: 1px solid #f0c2c2; }
    .bottom-cards { display: grid; grid-template-columns: 1.12fr 0.88fr; gap: 12px; }
    .coach-box { padding: 8px 10px; border-radius: 10px; background: var(--surface-soft); border: 1px solid #e4ecf2; font-size: 9.5px; line-height: 1.48; }
    .coach-box code { background: #e6eef5; padding: 1px 4px; border-radius: 4px; font-size: 9px; }
    .log-list { margin: 7px 0 0; padding: 0; list-style: none; max-height: 82px; overflow-y: auto; font-size: 9px; }
    .log-list li { padding: 3.5px 0; border-bottom: 1px solid #edf2f6; display: flex; justify-content: space-between; gap: 6px; color: #5c7080; }
    .rank-list { margin: 4px 0 8px; padding: 0; list-style: none; display: grid; gap: 4px; }
    .rank-list li { background: var(--surface-soft); border: 1px solid #e7eef3; border-radius: 8px; padding: 5px 8px; font-size: 9px; display: flex; justify-content: space-between; align-items: center; gap: 6px; }
    @media (max-width: 960px) {
      .split-layout { grid-template-columns: 1fr; }
      .bottom-cards { grid-template-columns: 1fr; }
      .cinema-stage { height: 280px; }
    }
  </style>
</head>
<body class="lab-split-body">
  <div class="split-layout">
    <aside class="left-column">
      <section class="panel-box">
        <div class="brand-bar">
          <div class="brand-badge">LAB</div>
          <div>
            <div class="kicker">LABNIM · CREDENCIADO</div>
            <h1>NIM MISÈRE</h1>
            <p>Quem retira a última peça perde.</p>
          </div>
        </div>

        <div class="form-grid">
          <label class="field full">
            <span>JOGADOR CREDENCIADO</span>
            <input type="text" id="playerNameInput" list="jogadoresList" maxlength="80"
              placeholder="Digite seu nome"
              value="<?= htmlspecialchars($jogadorCredenciado, ENT_QUOTES, 'UTF-8') ?>" />
            <datalist id="jogadoresList">
              <?php foreach ($listaNomes as $nm): ?>
                <option value="<?= htmlspecialchars($nm, ENT_QUOTES, 'UTF-8') ?>"></option>
              <?php endforeach; ?>
            </datalist>
          </label>

          <div class="pile-selector-row">
            <span style="font-size:8px; font-weight:800; letter-spacing:0.7px; color:var(--muted); display:block">
              QUANTIDADE DE PILHAS (PADRÃO SIMPLES: 3 PILHAS)
            </span>
            <div class="pile-pills" id="pileSelector">
              <button type="button" class="pile-pill active" data-piles="3">3 pilhas</button>
              <button type="button" class="pile-pill" data-piles="4">4 pilhas</button>
              <button type="button" class="pile-pill" data-piles="5">5 pilhas</button>
              <button type="button" class="pile-pill" data-piles="6">6 pilhas</button>
            </div>
          </div>

          <div class="max-pile-box">
            <div class="max-pile-top">
              <span>MÁXIMO POR PILHA (ATÉ 15)</span>
              <span id="maxPileBadge">Padrão simples: 2, 3, 4</span>
            </div>
            <div class="max-pile-controls">
              <input type="range" id="maxPileRange" min="1" max="15" value="4" />
              <input type="number" id="maxPileInput" min="1" max="15" value="4" />
            </div>
          </div>

          <label class="field">
            <span>INÍCIO</span>
            <select id="starterSelect">
              <option value="player">Você</option>
              <option value="ai">Computador</option>
            </select>
          </label>

          <label class="field">
            <span>ADVERSÁRIO</span>
            <select id="opponentSelect">
              <option value="pc">Computador</option>
              <option value="local">Mesmo PC (2P)</option>
              <option value="rede">Rede local</option>
            </select>
          </label>

          <label class="field full" id="secondPlayerField" style="display:none">
            <span>NOME DO JOGADOR 2</span>
            <input type="text" id="secondPlayerName" maxlength="80" placeholder="Jogador 2" />
          </label>

          <label class="field full" id="modeField">
            <span>MODO DE APOIO</span>
            <select id="modeSelect">
              <option value="coach">Treino (dica XOR)</option>
              <option value="challenge">Desafio (sem dica)</option>
            </select>
          </label>

          <div class="net-controls">
            <button id="roomCreateBtn" class="btn" type="button" style="display:none">Criar sala</button>
            <div class="field" id="roomCodeField" style="display:none; width:82px">
              <span>CÓDIGO</span>
              <input type="text" id="roomCodeInput" maxlength="6" placeholder="ABC123" />
            </div>
            <button id="roomJoinBtn" class="btn" type="button" style="display:none">Entrar</button>
            <span id="roomStatus" style="display:none; font-size:9.5px; font-weight:700; color:#2f6483"></span>
          </div>
        </div>
      </section>

      <section class="panel-box">
        <div class="kicker">ÁREAS DO LABORATÓRIO</div>
        <div class="sector-picker" id="sectorPicker">
          <button type="button" class="sector-btn active" data-sector="laboratorio">
            <strong>01 · Laboratório</strong>
            <small>Rotina &amp; boas práticas</small>
          </button>
          <button type="button" class="sector-btn" data-sector="bioquimica">
            <strong>02 · Bioquímica</strong>
            <small>Dosagens &amp; cinética</small>
          </button>
          <button type="button" class="sector-btn" data-sector="cq">
            <strong>03 · Controle de Qualidade</strong>
            <small>CIQ, regras &amp; exatidão</small>
          </button>
          <button type="button" class="sector-btn" data-sector="hematologia">
            <strong>04 · Hematologia</strong>
            <small>Citologia &amp; hemograma</small>
          </button>
          <button type="button" class="sector-btn" data-sector="bacteriologia">
            <strong>05 · Bacteriologia</strong>
            <small>Cultura &amp; identificação</small>
          </button>
          <button type="button" class="sector-btn" data-sector="pre_analitico">
            <strong>06 · Pré-analítico</strong>
            <small>Coleta, preparo &amp; amostras</small>
          </button>
        </div>
      </section>
    </aside>

    <main class="right-column">
      <section class="panel-box">
        <div class="arena-head">
          <div>
            <div class="kicker" id="gameKicker">LABNIM · CENÁRIO INICIANTE</div>
            <h2 id="gameTitle">Conter os grupos sem pegar a última peça.</h2>
            <p id="gameSubtitle">Clique em peças do mesmo grupo e confirme a jogada.</p>
          </div>
          <div class="turn-pill">
            <span class="turn-dot"></span>
            <span id="turnText">Sua vez de jogar</span>
          </div>
        </div>

        <div class="counts-row">
          <div class="color-badges" id="legendCounts"></div>
          <div id="metaNote" style="font-size:9px; color:var(--muted)">3 pilhas · 2, 3, 4 (9 peças)</div>
        </div>

        <div class="battle-field">
          <div class="cinema-stage" id="cinemaStage">
            <svg id="cinemaSvg" class="cinema-svg" viewBox="0 0 860 320" preserveAspectRatio="xMidYMid meet" aria-hidden="true">
              <defs>
                <radialGradient id="bgMicroGlow" cx="42%" cy="46%" r="62%">
                  <stop offset="0%" stop-color="#ffffff" stop-opacity="0.98"/>
                  <stop offset="58%" stop-color="#f2f7fb" stop-opacity="0.78"/>
                  <stop offset="100%" stop-color="#dce8f2" stop-opacity="0.95"/>
                </radialGradient>
                <filter id="softShadow" x="-30%" y="-30%" width="160%" height="160%">
                  <feDropShadow dx="0" dy="2.5" stdDeviation="2.6" flood-color="#1a3142" flood-opacity="0.16"/>
                </filter>
              </defs>
              <rect x="0" y="0" width="860" height="320" fill="url(#bgMicroGlow)"/>
              <g id="layerPieces"></g>
            </svg>
            <div id="hitZonesLayer" class="hit-zones-layer"></div>
          </div>

          <div class="battle-caption">
            <strong id="sceneCaptionTitle">LABORATÓRIO</strong>
            <span id="sceneCaptionText">Selecione peças de um único grupo e clique em Confirmar jogada.</span>
          </div>
        </div>

        <div class="arena-toolbar">
          <a href="index.php?nova_pergunta=1" class="btn">← Nova pergunta de acesso</a>
          <a href="../admin/index.php" class="btn">Painel Admin</a>
        </div>

        <div class="arena-footer">
          <div class="sel-text" id="selectionInfo">Nenhuma peça selecionada.</div>
          <div class="arena-actions">
            <button id="clearBtn" class="btn" type="button" disabled>Limpar</button>
            <button id="shuffleBtn" class="btn" type="button">↻ Embaralhar</button>
            <button id="confirmBtn" class="btn btn-primary" type="button" disabled>Confirmar jogada →</button>
            <button id="resetBtn" class="btn btn-primary" type="button">Nova partida ＋</button>
          </div>
        </div>

        <div id="endBanner" class="end-banner"></div>
      </section>

      <div class="bottom-cards">
        <section class="panel-box">
          <div class="kicker">ESTRATÉGIA &amp; HISTÓRICO</div>
          <h3 style="margin:2px 0 6px; font-size:12px">Central de análise</h3>
          <div id="xorCoachText" class="coach-box"></div>
          <ul id="logList" class="log-list"></ul>
        </section>

        <aside class="panel-box">
          <div class="kicker">PLACAR</div>
          <h3 style="margin:2px 0 6px; font-size:12px">Hall da pausa</h3>

          <div style="font-size:8.5px; font-weight:800; color:var(--muted)">MAIS VITÓRIAS</div>
          <ol id="rankVitorias" class="rank-list">
            <?php if (empty($rankingsIniciais['vitorias'])): ?>
              <li><span>Nenhuma vitória registrada ainda.</span></li>
            <?php else: ?>
              <?php foreach ($rankingsIniciais['vitorias'] as $i => $j): ?>
                <li>
                  <span><strong><?= ($i + 1) ?>.</strong> <?= htmlspecialchars($j['nome'], ENT_QUOTES, 'UTF-8') ?></span>
                  <span><strong><?= (int)$j['vitorias'] ?></strong> vit.</span>
                </li>
              <?php endforeach; ?>
            <?php endif; ?>
          </ol>

          <div style="font-size:8.5px; font-weight:800; color:var(--muted)">MELHOR APROVEITAMENTO</div>
          <ol id="rankPercentual" class="rank-list" style="margin-bottom:0">
            <?php if (empty($rankingsIniciais['percentual'])): ?>
              <li><span>O ranking será atualizado após as partidas.</span></li>
            <?php else: ?>
              <?php foreach ($rankingsIniciais['percentual'] as $i => $j): ?>
                <li>
                  <span><strong><?= ($i + 1) ?>.</strong> <?= htmlspecialchars($j['nome'], ENT_QUOTES, 'UTF-8') ?></span>
                  <span><strong><?= number_format((float)$j['pct_vitorias'], 1, ',', '.') ?>%</strong></span>
                </li>
              <?php endforeach; ?>
            <?php endif; ?>
          </ol>
        </aside>
      </div>
    </main>
  </div>

  <script>
    (function () {
      const ALL_GROUPS = {
        azul:    { shortName: 'Grupo A', default3: 2, fill: '#5ca3cf', stroke: '#276185' },
        verde:   { shortName: 'Grupo B', default3: 3, fill: '#5bb087', stroke: '#266d4c' },
        coral:   { shortName: 'Grupo C', default3: 4, fill: '#e0867e', stroke: '#994740' },
        ambar:   { shortName: 'Grupo D', default3: 3, fill: '#e2a84b', stroke: '#8c5d12' },
        violeta: { shortName: 'Grupo E', default3: 3, fill: '#9774cc', stroke: '#5b3b8c' },
        ciano:   { shortName: 'Grupo F', default3: 2, fill: '#4eb3c2', stroke: '#1d6873' }
      };
      const GROUP_ORDER = ['azul', 'verde', 'coral', 'ambar', 'violeta', 'ciano'];
      const SVG_NS = 'http://www.w3.org/2000/svg';
      const STAGE_W = 860, STAGE_H = 320;

      function elSvg(tag, attrs = {}) {
        const node = document.createElementNS(SVG_NS, tag);
        for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, String(v));
        return node;
      }

      let activeSector = 'laboratorio';
      let pileCount = 3;
      let maxPerPile = 4;
      let currentGroupSizes = {};
      let pieces = [];
      let selectedIds = [];
      let turn = 'player';
      let gameOver = false;
      let moveCount = 0;
      let applyingMove = false;
      let aiTimer = null;
      let roomCode = '', roomToken = '', roomSide = -1, networkTurn = 0, roomPoll = null, roomBusy = false;
      let localNames = ['Jogador 1', 'Jogador 2'];

      const playerNameInput = document.getElementById('playerNameInput');
      const pilePills = document.querySelectorAll('.pile-pill');
      const maxPileRange = document.getElementById('maxPileRange');
      const maxPileInput = document.getElementById('maxPileInput');
      const maxPileBadge = document.getElementById('maxPileBadge');
      const starterSelect = document.getElementById('starterSelect');
      const opponentSelect = document.getElementById('opponentSelect');
      const secondPlayerField = document.getElementById('secondPlayerField');
      const secondPlayerName = document.getElementById('secondPlayerName');
      const modeSelect = document.getElementById('modeSelect');
      const modeField = document.getElementById('modeField');
      const roomCreateBtn = document.getElementById('roomCreateBtn');
      const roomCodeField = document.getElementById('roomCodeField');
      const roomCodeInput = document.getElementById('roomCodeInput');
      const roomJoinBtn = document.getElementById('roomJoinBtn');
      const roomStatus = document.getElementById('roomStatus');
      const sectorBtns = document.querySelectorAll('.sector-btn');
      const gameTitleEl = document.getElementById('gameTitle');
      const turnTextEl = document.getElementById('turnText');
      const legendCountsEl = document.getElementById('legendCounts');
      const metaNoteEl = document.getElementById('metaNote');
      const layerPieces = document.getElementById('layerPieces');
      const hitZonesLayer = document.getElementById('hitZonesLayer');
      const sceneCaptionTitleEl = document.getElementById('sceneCaptionTitle');
      const selectionInfoEl = document.getElementById('selectionInfo');
      const clearBtn = document.getElementById('clearBtn');
      const shuffleBtn = document.getElementById('shuffleBtn');
      const confirmBtn = document.getElementById('confirmBtn');
      const resetBtn = document.getElementById('resetBtn');
      const endBannerEl = document.getElementById('endBanner');
      const xorCoachEl = document.getElementById('xorCoachText');
      const logListEl = document.getElementById('logList');
      const rankVitoriasEl = document.getElementById('rankVitorias');
      const rankPercentualEl = document.getElementById('rankPercentual');

      function escapeHtml(str) {
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
      }
      function getActiveGroupKeys() { return GROUP_ORDER.slice(0, pileCount); }
      function buildGroupSizes() {
        const sizes = {};
        getActiveGroupKeys().forEach((k) => {
          if (pileCount === 3 && maxPerPile === 4) sizes[k] = ALL_GROUPS[k].default3;
          else if (pileCount === 3 && maxPerPile < 4) sizes[k] = Math.min(maxPerPile, ALL_GROUPS[k].default3);
          else sizes[k] = Math.floor(Math.random() * maxPerPile) + 1;
        });
        return sizes;
      }
      function fisherYatesShuffle(arr) {
        const copy = [...arr];
        for (let i = copy.length - 1; i > 0; i--) {
          const j = Math.floor(Math.random() * (i + 1));
          [copy[i], copy[j]] = [copy[j], copy[i]];
        }
        return copy;
      }
      function getCounts() {
        const c = {};
        for (const k of getActiveGroupKeys()) c[k] = 0;
        for (const p of pieces) if (!p.empty && Object.prototype.hasOwnProperty.call(c, p.color)) c[p.color]++;
        return c;
      }
      function totalRemaining() { return Object.values(getCounts()).reduce((a, b) => a + b, 0); }
      function calcXor(c) { return getActiveGroupKeys().reduce((acc, k) => acc ^ (c[k] || 0), 0); }
      function getSelectedColor() {
        if (!selectedIds.length) return null;
        const p = pieces.find(x => x.id === selectedIds[0]);
        return p ? p.color : null;
      }
      function isInputLocked() {
        if (gameOver || applyingMove) return true;
        if (opponentSelect.value === 'rede') return !roomToken || roomSide !== networkTurn;
        if (opponentSelect.value === 'local') return false;
        return turn !== 'player';
      }
      function toggleSelect(id) {
        if (isInputLocked()) return;
        const p = pieces.find(x => x.id === id);
        if (!p || p.empty) return;
        const activeColor = getSelectedColor();
        if (activeColor && activeColor !== p.color) return;
        const idx = selectedIds.indexOf(id);
        if (idx >= 0) selectedIds.splice(idx, 1);
        else selectedIds.push(id);
        renderBoard();
      }
      function computeBestMove(counts) {
        const keys = getActiveGroupKeys();
        const piles = keys.map(k => counts[k] || 0);
        const moreThanOne = piles.filter(x => x > 1).length;
        const ones = piles.filter(x => x === 1).length;
        if (moreThanOne === 0) {
          for (const k of keys) if ((counts[k] || 0) === 1) return { color: k, remove: 1 };
        }
        if (moreThanOne === 1) {
          const bigKey = keys.find(k => (counts[k] || 0) > 1);
          const bigVal = counts[bigKey] || 0;
          const targetBig = (ones % 2 === 1) ? 0 : 1;
          const remove = bigVal - targetBig;
          if (remove >= 1 && remove <= bigVal) return { color: bigKey, remove };
        }
        const xorSum = piles.reduce((acc, v) => acc ^ v, 0);
        if (xorSum !== 0) {
          for (const k of keys) {
            const val = counts[k] || 0;
            const target = val ^ xorSum;
            if (target < val) return { color: k, remove: val - target };
          }
        }
        for (const k of keys) if ((counts[k] || 0) > 0) return { color: k, remove: 1 };
        return null;
      }
      function addLog(actor, color, removed) {
        const c = getCounts();
        const resumo = getActiveGroupKeys().map(k => `${ALL_GROUPS[k].shortName.slice(-1)}:${c[k]}`).join(' · ');
        const li = document.createElement('li');
        li.innerHTML = `<span><strong>${escapeHtml(actor)}</strong> retirou <strong>${removed}</strong> (${ALL_GROUPS[color].shortName})</span><span>${resumo}</span>`;
        logListEl.prepend(li);
      }
      function renderRankings(rankings) {
        if (!rankings) return;
        rankVitoriasEl.innerHTML = (!rankings.vitorias || !rankings.vitorias.length)
          ? '<li><span>Nenhuma vitória registrada ainda.</span></li>'
          : rankings.vitorias.map((j, i) => `<li><span><strong>${i + 1}.</strong> ${escapeHtml(j.nome)}</span><span><strong>${j.vitorias}</strong> vit.</span></li>`).join('');
        rankPercentualEl.innerHTML = (!rankings.percentual || !rankings.percentual.length)
          ? '<li><span>O ranking será atualizado após as partidas.</span></li>'
          : rankings.percentual.map((j, i) => `<li><span><strong>${i + 1}.</strong> ${escapeHtml(j.nome)}</span><span><strong>${Number(j.pct_vitorias).toFixed(1).replace('.', ',')}%</strong></span></li>`).join('');
      }
      function salvarResultadoNoBanco(vencedor) {
        const fd = new FormData();
        fd.append('acao', 'salvar_resultado');
        fd.append('jogador', (playerNameInput.value || '').trim() || 'Visitante');
        fd.append('iniciou', starterSelect.value);
        fd.append('modo', modeSelect.value);
        fd.append('vencedor', vencedor);
        fd.append('turnos', String(moveCount));
        fetch(window.location.href, { method: 'POST', body: fd })
          .then(r => r.json())
          .then(d => { if (d && d.ok && d.rankings) renderRankings(d.rankings); })
          .catch(() => {});
      }
      function checkEndGame(lastActor) {
        if (totalRemaining() === 0) {
          gameOver = true;
          if (opponentSelect.value === 'local') {
            const perdedor = turn === 'player' ? localNames[0] : localNames[1];
            const vencedor = turn === 'player' ? localNames[1] : localNames[0];
            endBannerEl.className = 'end-banner lose';
            endBannerEl.textContent = `${perdedor} retirou a última peça. ${vencedor} venceu!`;
          } else if (lastActor === 'Você') {
            endBannerEl.className = 'end-banner lose';
            endBannerEl.textContent = 'Você retirou a última peça. No Nim Misère, quem pega a última perde.';
            if (opponentSelect.value === 'pc') salvarResultadoNoBanco('ai');
          } else {
            endBannerEl.className = 'end-banner win';
            endBannerEl.textContent = 'O computador retirou a última peça. Você venceu!';
            if (opponentSelect.value === 'pc') salvarResultadoNoBanco('player');
          }
          renderBoard();
          return true;
        }
        return false;
      }
      function applyMove(actor, color, count) {
        if (applyingMove || gameOver) return;
        applyingMove = true;
        confirmBtn.disabled = true;
        try {
          const targetIds = new Set(selectedIds);
          let removed = 0;
          if (actor === 'Você' || opponentSelect.value === 'local') {
            for (const p of pieces) {
              if (!p.empty && p.color === color && targetIds.has(p.id) && removed < count) {
                p.empty = true; removed++;
              }
            }
          }
          for (const p of pieces) {
            if (!p.empty && p.color === color && removed < count) {
              p.empty = true; removed++;
            }
          }
          if (removed <= 0) return;
          moveCount++;
          selectedIds = [];
          addLog(actor, color, removed);
          if (checkEndGame(actor)) return;
          if (opponentSelect.value === 'local') turn = (turn === 'player') ? 'ai' : 'player';
          else turn = (actor === 'Você') ? 'ai' : 'player';
        } finally {
          applyingMove = false;
        }
        renderBoard();
        if (aiTimer) { clearTimeout(aiTimer); aiTimer = null; }
        if (opponentSelect.value === 'pc' && turn === 'ai' && !gameOver) {
          aiTimer = setTimeout(() => {
            aiTimer = null;
            const mv = computeBestMove(getCounts());
            if (mv) applyMove('Computador', mv.color, mv.remove);
          }, 450);
        }
      }
      function renderCoach() {
        if (modeSelect.value === 'challenge') {
          xorCoachEl.innerHTML = 'Modo <strong>Desafio</strong> ativo: evite ser o último a retirar peças.';
          return;
        }
        const c = getCounts();
        const xorVal = calcXor(c);
        const best = computeBestMove(c);
        const hint = best ? `Sugestão: retire <strong>${best.remove}</strong> de <strong>${ALL_GROUPS[best.color].shortName}</strong>.` : 'Sem peças restantes.';
        const linhas = getActiveGroupKeys().map(k => {
          const v = c[k] || 0;
          return `<strong>${ALL_GROUPS[k].shortName}:</strong> ${v} (<code>${v.toString(2).padStart(3, '0')}</code>)`;
        }).join(' · ');
        xorCoachEl.innerHTML = `<div>${linhas}</div><div style="margin-top:3px"><strong>XOR:</strong> ${xorVal} · ${hint}</div>`;
      }
      function renderBoard() {
        const c = getCounts();
        const keys = getActiveGroupKeys();
        const total = keys.reduce((s, k) => s + (currentGroupSizes[k] ?? ALL_GROUPS[k].default3), 0);
        const simplesTxt = (pileCount === 3 && maxPerPile === 4) ? '2, 3, 4 · ' : '';
        metaNoteEl.textContent = `${pileCount} pilhas · ${simplesTxt}${total} peças`;
        legendCountsEl.innerHTML = keys.map(k => `<span class="c-badge ${k}">${ALL_GROUPS[k].shortName}: ${c[k] || 0}</span>`).join('');

        if (gameOver) turnTextEl.textContent = 'Partida encerrada';
        else if (opponentSelect.value === 'local') turnTextEl.textContent = `Vez de ${localNames[turn === 'player' ? 0 : 1]}`;
        else if (opponentSelect.value === 'rede') turnTextEl.textContent = roomSide === networkTurn ? 'Sua vez de jogar' : 'Aguardando adversário...';
        else turnTextEl.textContent = turn === 'player' ? 'Sua vez de jogar' : 'Computador pensando...';

        const alive = pieces.filter(p => !p.empty);
        const selSet = new Set(selectedIds);
        const cols = alive.length > 24 ? 8 : alive.length > 12 ? 6 : 5;
        const rows = Math.max(1, Math.ceil(alive.length / cols));
        const stepX = cols > 1 ? 660 / (cols - 1) : 0;
        const stepY = rows > 1 ? 210 / (rows - 1) : 0;
        const startX = 100, startY = rows === 1 ? 160 : 55;

        layerPieces.innerHTML = '';
        hitZonesLayer.innerHTML = '';
        const locked = isInputLocked();

        alive.forEach((p, i) => {
          const col = i % cols;
          const row = Math.floor(i / cols);
          const x = startX + col * stepX;
          const y = startY + row * stepY;
          const isSel = selSet.has(p.id);
          const grp = ALL_GROUPS[p.color] || ALL_GROUPS.azul;

          const g = elSvg('g', { transform: `translate(${x.toFixed(1)}, ${y.toFixed(1)})`, filter: 'url(#softShadow)' });
          g.appendChild(elSvg('circle', {
            cx: '0', cy: '0', r: '18',
            fill: isSel ? '#b5c1cb' : grp.fill,
            stroke: isSel ? '#566877' : grp.stroke,
            'stroke-width': isSel ? '3' : '2'
          }));
          layerPieces.appendChild(g);

          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'hit-target' + (locked ? ' locked' : '');
          btn.style.left = ((x / STAGE_W) * 100).toFixed(2) + '%';
          btn.style.top = ((y / STAGE_H) * 100).toFixed(2) + '%';
          btn.setAttribute('aria-label', grp.shortName);
          btn.addEventListener('click', (ev) => { ev.preventDefault(); toggleSelect(p.id); });
          hitZonesLayer.appendChild(btn);
        });

        const activeColor = getSelectedColor();
        if (selectedIds.length > 0 && activeColor) {
          selectionInfoEl.textContent = `Selecionadas ${selectedIds.length} de ${ALL_GROUPS[activeColor].shortName}.`;
          clearBtn.disabled = locked;
          confirmBtn.disabled = locked;
        } else {
          selectionInfoEl.textContent = 'Nenhuma peça selecionada.';
          clearBtn.disabled = true;
          confirmBtn.disabled = true;
        }
        renderCoach();
      }
      function atualizarMaxBadge() {
        maxPileRange.value = String(maxPerPile);
        maxPileInput.value = String(maxPerPile);
        maxPileBadge.textContent = (pileCount === 3 && maxPerPile === 4) ? 'Padrão simples: 2, 3, 4' : `Máx: ${maxPerPile} por pilha`;
      }
      function startNewGame() {
        if (aiTimer) { clearTimeout(aiTimer); aiTimer = null; }
        applyingMove = false;
        currentGroupSizes = buildGroupSizes();
        const list = [];
        let seq = 1;
        for (const col of getActiveGroupKeys()) {
          for (let i = 0; i < currentGroupSizes[col]; i++) list.push({ id: seq++, color: col, empty: false });
        }
        pieces = fisherYatesShuffle(list);
        selectedIds = [];
        gameOver = false;
        moveCount = 0;
        endBannerEl.className = 'end-banner';
        endBannerEl.textContent = '';
        logListEl.innerHTML = '';
        turn = starterSelect.value;
        if (opponentSelect.value === 'local') {
          localNames = [(playerNameInput.value || '').trim() || 'Jogador 1', (secondPlayerName.value || '').trim() || 'Jogador 2'];
          turn = 'player';
        }
        renderBoard();
        if (opponentSelect.value === 'rede') return;
        const fd = new FormData();
        fd.append('acao', 'nova_partida');
        fetch(window.location.href, { method: 'POST', body: fd }).catch(() => {});
        if (turn === 'ai') aiTimer = setTimeout(() => {
          aiTimer = null;
          const mv = computeBestMove(getCounts());
          if (mv) applyMove('Computador', mv.color, mv.remove);
        }, 450);
      }

      pilePills.forEach(btn => btn.addEventListener('click', () => {
        pileCount = Number(btn.dataset.piles);
        pilePills.forEach(b => b.classList.toggle('active', Number(b.dataset.piles) === pileCount));
        atualizarMaxBadge();
        startNewGame();
      }));
      maxPileRange.addEventListener('input', () => { maxPileInput.value = maxPileRange.value; });
      maxPileRange.addEventListener('change', () => { maxPerPile = Math.max(1, Math.min(15, Number(maxPileRange.value) || 4)); atualizarMaxBadge(); startNewGame(); });
      maxPileInput.addEventListener('change', () => { maxPerPile = Math.max(1, Math.min(15, Number(maxPileInput.value) || 4)); atualizarMaxBadge(); startNewGame(); });
      sectorBtns.forEach(btn => btn.addEventListener('click', () => {
        activeSector = btn.dataset.sector;
        sectorBtns.forEach(b => b.classList.toggle('active', b.dataset.sector === activeSector));
        const titulo = btn.querySelector('strong').textContent;
        sceneCaptionTitleEl.textContent = titulo.toUpperCase();
        gameTitleEl.textContent = `${titulo} · Estratégia Nim Misère.`;
      }));
      clearBtn.addEventListener('click', () => { selectedIds = []; renderBoard(); });
      shuffleBtn.addEventListener('click', () => { pieces = fisherYatesShuffle(pieces); selectedIds = []; renderBoard(); });
      confirmBtn.addEventListener('click', () => {
        const col = getSelectedColor();
        const qtd = selectedIds.length;
        if (!col || qtd <= 0 || isInputLocked()) return;
        if (opponentSelect.value === 'rede') { enviarJogadaRede(col, qtd); return; }
        applyMove(opponentSelect.value === 'local' ? localNames[turn === 'player' ? 0 : 1] : 'Você', col, qtd);
      });
      resetBtn.addEventListener('click', async () => {
        if (opponentSelect.value === 'rede' && roomToken) {
          const d = await postGame({ acao: 'rede_nova', codigo: roomCode, token: roomToken, pilhas: pileCount, max_pilha: maxPerPile });
          if (d.ok) aplicarEstadoRede(d.estado);
          return;
        }
        startNewGame();
      });
      starterSelect.addEventListener('change', startNewGame);
      modeSelect.addEventListener('change', renderCoach);
      secondPlayerName.addEventListener('change', () => { if (opponentSelect.value === 'local') startNewGame(); });
      playerNameInput.addEventListener('change', () => { if (opponentSelect.value === 'local') startNewGame(); });

      function postGame(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        return fetch(window.location.href, { method: 'POST', body: fd }).then(r => r.json());
      }
      function pararPollingRede() { if (roomPoll) { clearInterval(roomPoll); roomPoll = null; } }
      function aplicarEstadoRede(st) {
        if (!st) return;
        if (st.pilhas) { pileCount = Number(st.pilhas); pilePills.forEach(b => b.classList.toggle('active', Number(b.dataset.piles) === pileCount)); }
        if (st.max_pilha) { maxPerPile = Math.max(1, Math.min(15, Number(st.max_pilha))); atualizarMaxBadge(); }
        pieces = (st.pecas || []).map(p => ({ id: Number(p.id), color: p.color, empty: !!p.empty }));
        currentGroupSizes = { ...getCounts() };
        selectedIds = [];
        moveCount = Number(st.jogadas || 0);
        gameOver = !!st.gameOver;
        networkTurn = Number(st.turno);
        turn = (roomSide === networkTurn) ? 'player' : 'ai';
        if (gameOver) {
          endBannerEl.className = 'end-banner ' + (Number(st.vencedor) === roomSide ? 'win' : 'lose');
          endBannerEl.textContent = st.mensagem || 'Partida encerrada.';
        } else endBannerEl.className = 'end-banner';
        renderBoard();
        roomStatus.textContent = st.status === 'aguardando' ? `Sala ${roomCode} · aguardando jogador 2` : `Sala ${roomCode} · ${st.jogadores[0]} × ${st.jogadores[1]}`;
      }
      function iniciarPollingRede() {
        pararPollingRede();
        roomPoll = setInterval(async () => {
          if (!roomToken || roomBusy) return;
          try { const d = await postGame({ acao: 'rede_estado', codigo: roomCode, token: roomToken }); if (d.ok) aplicarEstadoRede(d.estado); } catch (e) {}
        }, 900);
      }
      async function criarSalaRede() {
        const d = await postGame({ acao: 'rede_criar', nome: (playerNameInput.value || '').trim() || 'Jogador 1', cenario: activeSector, pilhas: pileCount, max_pilha: maxPerPile });
        if (!d.ok) { alert(d.erro || 'Erro ao criar sala.'); return; }
        roomCode = d.codigo; roomToken = d.token; roomSide = 0;
        roomCodeInput.value = roomCode; roomCodeField.style.display = 'flex'; roomJoinBtn.style.display = 'none'; roomStatus.style.display = 'inline';
        aplicarEstadoRede(d.estado); iniciarPollingRede();
        alert(`Sala criada: ${roomCode}`);
      }
      async function entrarSalaRede() {
        const codigo = (roomCodeInput.value || '').trim().toUpperCase();
        if (codigo.length !== 6) { alert('Digite o código de 6 caracteres.'); return; }
        const d = await postGame({ acao: 'rede_entrar', codigo, nome: (playerNameInput.value || '').trim() || 'Jogador 2' });
        if (!d.ok) { alert(d.erro || 'Erro ao entrar.'); return; }
        roomCode = d.codigo; roomToken = d.token; roomSide = 1; roomStatus.style.display = 'inline';
        aplicarEstadoRede(d.estado); iniciarPollingRede();
      }
      async function enviarJogadaRede(cor, quantidade) {
        if (roomBusy) return; roomBusy = true;
        try {
          const d = await postGame({ acao: 'rede_jogada', codigo: roomCode, token: roomToken, cor, quantidade });
          if (d.ok) aplicarEstadoRede(d.estado); else alert(d.erro || 'Jogada inválida.');
        } finally { roomBusy = false; }
      }
      opponentSelect.addEventListener('change', () => {
        pararPollingRede();
        roomCode = ''; roomToken = ''; roomSide = -1;
        roomStatus.style.display = 'none'; roomCodeField.style.display = 'none'; roomJoinBtn.style.display = 'none'; roomCreateBtn.style.display = 'none';
        const modo = opponentSelect.value;
        secondPlayerField.style.display = modo === 'local' ? 'flex' : 'none';
        modeField.style.display = modo === 'pc' ? 'flex' : 'none';
        starterSelect.parentElement.style.display = modo === 'pc' ? 'flex' : 'none';
        if (modo === 'rede') {
          roomCreateBtn.style.display = 'inline-flex'; roomCodeField.style.display = 'flex'; roomJoinBtn.style.display = 'inline-flex';
          roomStatus.style.display = 'inline'; roomStatus.textContent = 'Crie ou entre em uma sala.';
        }
        startNewGame();
      });
      roomCreateBtn.addEventListener('click', criarSalaRede);
      roomJoinBtn.addEventListener('click', entrarSalaRede);
      window.addEventListener('beforeunload', pararPollingRede);

      atualizarMaxBadge();
      startNewGame();
    })();
  </script>
</body>
</html>
