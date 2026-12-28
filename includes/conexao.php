<?php
// Modelo de conexão MySQLi para o Labnim.
// Copie este arquivo para "includes/conexao.php" e preencha com os dados do seu ambiente.

$host = '127.0.0.1';
$usuario = 'root';
$senha = '';
$banco = 'labnim_db';

$conexao = @new mysqli($host, $usuario, $senha, $banco);

if ($conexao->connect_errno) {
    $conexao = null;
} else {
    $conexao->set_charset('utf8mb4');
}
