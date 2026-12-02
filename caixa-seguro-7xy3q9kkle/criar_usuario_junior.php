<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config/database.php';

echo "Criando usuário Junior\n";

try {
    $senha = getenv('JUNIOR_PASSWORD');
    if ($senha === false || strlen($senha) < 12) {
        throw new RuntimeException('Defina JUNIOR_PASSWORD com pelo menos 12 caracteres antes de executar este script.');
    }

    $database = new Database();
    $db = $database->getConnection();
    
    if (!$db) {
        throw new Exception('Não foi possível conectar ao banco de dados. Verifique se o MySQL está rodando.');
    }
    
    // Verificar se já existe
    $check = $db->prepare("SELECT id FROM usuarios WHERE email = 'junior@sistema.com'");
    $check->execute();
    
    if ($check->fetch()) {
        echo "Usuário 'junior' já existe. Nenhuma alteração foi feita.\n";
        exit;
    }
    
    // Criar usuário junior
    $nome = 'Junior';
    $usuario = 'junior';
    $email = 'junior@sistema.com';
    $senhaHash = password_hash($senha, PASSWORD_DEFAULT);
    $perfil = 'admin';
    
    // Verificar se a tabela tem coluna 'usuario'
    $columns = $db->query("SHOW COLUMNS FROM usuarios LIKE 'usuario'");
    if ($columns->rowCount() == 0) {
        // Adicionar coluna usuario se não existir
        $db->exec("ALTER TABLE usuarios ADD COLUMN usuario VARCHAR(50) UNIQUE AFTER nome");
        echo "✅ Coluna 'usuario' adicionada à tabela<br>";
    }
    
    $query = "INSERT INTO usuarios (nome, usuario, email, senha, perfil, ativo) VALUES (?, ?, ?, ?, ?, 1)";
    $stmt = $db->prepare($query);
    $stmt->execute([$nome, $usuario, $email, $senhaHash, $perfil]);
    
    echo "Usuário 'junior' criado com sucesso.\n";
    
} catch (Exception $e) {
    fwrite(STDERR, 'Erro: ' . $e->getMessage() . "\n");
    exit(1);
}
?>