<?php
require_once __DIR__ . '/../includes/api-auth.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/menu-images.php';

header('Content-Type: application/json; charset=utf-8');

function responderErro($mensagem, $status) {
    http_response_code($status);
    echo json_encode(['success' => false, 'message' => $mensagem]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    responderErro('Método não permitido.', 405);
}

if (!isset($_SESSION['usuario_logado']) || $_SESSION['usuario_logado'] !== true) {
    responderErro('É necessário entrar no sistema.', 401);
}

$tamanhoRequisicao = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
$limitePostConfigurado = trim((string) ini_get('post_max_size'));
if (
    $tamanhoRequisicao > 0
    && preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $limitePostConfigurado, $partesLimite)
) {
    $multiplicadores = ['' => 1, 'K' => 1024, 'M' => 1024 * 1024, 'G' => 1024 * 1024 * 1024];
    $unidade = strtoupper($partesLimite[2] ?? '');
    $limitePostBytes = (int) ((float) $partesLimite[1] * $multiplicadores[$unidade]);
    if ($tamanhoRequisicao > $limitePostBytes) {
        responderErro(
            'O total das imagens excede o limite de envio configurado no servidor. Reduza o tamanho dos arquivos ou envie menos imagens por vez.',
            413
        );
    }
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        responderErro('Dados inválidos.', 400);
    }
} else {
    $input = $_POST;
}

$hasMenuFields = array_key_exists('nome_publico', $input)
    || array_key_exists('descricao_publica', $input)
    || array_key_exists('imagem_url', $input)
    || array_key_exists('opcoes_json', $input);
foreach (array_keys($_FILES) as $fileField) {
    if ($fileField === 'imagem' || strpos($fileField, 'opcao_imagem_') === 0) {
        $hasMenuFields = true;
        break;
    }
}

if ($hasMenuFields) {
    $token = $_POST['csrf_token'] ?? '';
    if (
        !isset($_SESSION['csrf_produto'])
        || !is_string($_SESSION['csrf_produto'])
        || !is_string($token)
        || !hash_equals($_SESSION['csrf_produto'], $token)
    ) {
        responderErro('Sessão expirada. Recarregue o formulário e tente novamente.', 403);
    }
}

$produtoIdInput = $input['id'] ?? null;
if ($produtoIdInput === null || $produtoIdInput === '') {
    $produtoId = null;
} else {
    $produtoId = filter_var($produtoIdInput, FILTER_VALIDATE_INT);
    if (!$produtoId || $produtoId < 1) {
        responderErro('Identificador de produto inválido.', 400);
    }
}
$nomeInput = $input['nome'] ?? '';
$precoInput = $input['preco'] ?? '';
if (!is_string($nomeInput) || !is_scalar($precoInput)) {
    responderErro('Confira nome e preço informados.', 400);
}
$custoInformado = array_key_exists('custo', $input);
$custo = null;
if ($custoInformado) {
    $custoInput = $input['custo'];
    if ($custoInput !== null && !is_scalar($custoInput)) {
        responderErro('Confira o custo unitário informado.', 400);
    }
    $custoTexto = str_replace(',', '.', trim((string) ($custoInput ?? '')));
    if ($custoTexto !== '' && !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $custoTexto)) {
        responderErro('Informe um custo unitário válido ou deixe o campo vazio.', 400);
    }
    $custo = $custoTexto === '' ? null : $custoTexto;
}
$nome = trim($nomeInput);
$categoriaId = filter_var($input['categoria_id'] ?? null, FILTER_VALIDATE_INT);
$preco = str_replace(',', '.', trim((string) $precoInput));
$estoqueMinimo = filter_var($input['estoque_minimo'] ?? null, FILTER_VALIDATE_INT);
$estoqueInicial = filter_var($input['estoque_inicial'] ?? 0, FILTER_VALIDATE_INT);
$nomeComprimento = preg_match_all('/./us', $nome, $caracteresNome);

if (
    $nome === ''
    || $nomeComprimento === false
    || $nomeComprimento > 100
    || !$categoriaId
    || $categoriaId < 1
    || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $preco)
    || $estoqueMinimo === false
    || $estoqueMinimo < 0
    || $estoqueInicial === false
    || $estoqueInicial < 0
) {
    responderErro('Confira nome, categoria, preço e estoque informados.', 400);
}

$nomePublico = null;
$descricaoPublica = null;
$opcoes = null;
if ($hasMenuFields) {
    $nomePublicoInput = $input['nome_publico'] ?? '';
    $descricaoPublicaInput = $input['descricao_publica'] ?? '';
    if (!is_string($nomePublicoInput) || !is_string($descricaoPublicaInput)) {
        responderErro('Confira o nome público e a descrição informados.', 400);
    }
    $nomePublicoInput = trim($nomePublicoInput);
    $descricaoPublicaInput = trim($descricaoPublicaInput);
    $nomePublicoComprimento = preg_match_all('/./us', $nomePublicoInput, $caracteresNomePublico);
    $descricaoComprimento = preg_match_all('/./us', $descricaoPublicaInput, $caracteresDescricaoPublica);
    if (
        $nomePublicoComprimento === false
        || $nomePublicoComprimento > 100
        || $descricaoComprimento === false
        || $descricaoComprimento > 1000
    ) {
        responderErro('Nome público ou descrição excede o limite permitido.', 400);
    }

    $nomePublico = $nomePublicoInput === '' ? null : $nomePublicoInput;
    $descricaoPublica = $descricaoPublicaInput === '' ? null : $descricaoPublicaInput;
    $imagemProdutoUrlInformada = array_key_exists('imagem_url', $input);
    $imagemProdutoUrl = $input['imagem_url'] ?? '';
    if (!is_string($imagemProdutoUrl) || strlen($imagemProdutoUrl) > 2048) {
        responderErro('A URL da imagem do produto é inválida.', 400);
    }
    $imagemProdutoUrl = trim($imagemProdutoUrl);
    if ($imagemProdutoUrl !== '' && !menuIsValidImageUrl($imagemProdutoUrl)) {
        responderErro('Informe uma URL HTTPS pública que aponte diretamente para uma imagem.', 400);
    }
    $imagemProdutoOrigem = $input['imagem_origem'] ?? '';
    if (!is_string($imagemProdutoOrigem) || !in_array($imagemProdutoOrigem, ['', 'arquivo', 'url'], true)) {
        responderErro('A origem da imagem do produto é inválida.', 400);
    }
    if ($imagemProdutoOrigem === 'url' && !$imagemProdutoUrlInformada) {
        responderErro('Informe a URL da imagem do produto.', 400);
    }
    $opcoesInput = json_decode((string) ($input['opcoes_json'] ?? '[]'), true);
    if (!is_array($opcoesInput) || count($opcoesInput) > 50) {
        responderErro('A lista de opções é inválida ou excede o limite de 50 itens.', 400);
    }
    $opcoes = [];
    foreach ($opcoesInput as $opcao) {
        if (!is_array($opcao)) {
            responderErro('Uma das opções informadas é inválida.', 400);
        }
        $opcaoNome = $opcao['nome_exibicao'] ?? '';
        $opcaoDescricao = $opcao['descricao'] ?? '';
        if (!is_string($opcaoNome) || !is_string($opcaoDescricao)) {
            responderErro('Confira o nome e a descrição de cada opção.', 400);
        }
        $opcaoNome = trim($opcaoNome);
        $opcaoDescricao = trim($opcaoDescricao);
        $opcaoNomeComprimento = preg_match_all('/./us', $opcaoNome, $caracteresOpcaoNome);
        $opcaoDescricaoComprimento = preg_match_all('/./us', $opcaoDescricao, $caracteresOpcaoDescricao);
        if (
            $opcaoNome === ''
            || $opcaoNomeComprimento === false
            || $opcaoNomeComprimento > 100
            || $opcaoDescricaoComprimento === false
            || $opcaoDescricaoComprimento > 1000
        ) {
            responderErro('Confira o nome e a descrição de cada opção.', 400);
        }
        $opcaoId = ($opcao['id'] ?? null) === null || ($opcao['id'] ?? '') === ''
            ? null
            : filter_var($opcao['id'], FILTER_VALIDATE_INT);
        if ($opcaoId !== null && (!$opcaoId || $opcaoId < 1)) {
            responderErro('Uma das opções possui identificador inválido.', 400);
        }
        $imagemOpcaoUrl = $opcao['imagem_url'] ?? '';
        if (!is_string($imagemOpcaoUrl) || strlen($imagemOpcaoUrl) > 2048) {
            responderErro('A URL da imagem da subcategoria é inválida.', 400);
        }
        $imagemOpcaoUrl = trim($imagemOpcaoUrl);
        if ($imagemOpcaoUrl !== '' && !menuIsValidImageUrl($imagemOpcaoUrl)) {
            responderErro('Informe uma URL HTTPS pública que aponte diretamente para a imagem da subcategoria.', 400);
        }
        $imagemOpcaoOrigem = $opcao['imagem_origem'] ?? '';
        if (!is_string($imagemOpcaoOrigem) || !in_array($imagemOpcaoOrigem, ['', 'arquivo', 'url'], true)) {
            responderErro('A origem da imagem da subcategoria é inválida.', 400);
        }
        if ($imagemOpcaoOrigem === 'url' && !array_key_exists('imagem_url', $opcao)) {
            responderErro('Informe a URL da imagem da subcategoria.', 400);
        }
        $opcoes[] = [
            'id' => $opcaoId,
            'nome' => $opcaoNome,
            'descricao' => $opcaoDescricao === '' ? null : $opcaoDescricao,
            'imagem_url' => $imagemOpcaoUrl,
            'imagem_url_informada' => array_key_exists('imagem_url', $opcao),
            'imagem_origem' => $imagemOpcaoOrigem
        ];
    }
}

$arquivoNovo = null;
$arquivosNovosOpcoes = [];
$db = null;
try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db) {
        throw new RuntimeException('Não foi possível conectar ao banco de dados.');
    }

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'produtos' AND COLUMN_NAME = 'custo'"
    );
    $stmt->execute();
    $custoColumnExists = (int) $stmt->fetchColumn() > 0;
    if ($custoInformado && $custo !== null && !$custoColumnExists) {
        responderErro('Para salvar o custo do produto, execute migracao_custo_produto.sql no banco de dados.', 409);
    }

    $stmt = $db->prepare('SELECT id FROM categorias WHERE id = :id');
    $stmt->execute([':id' => $categoriaId]);
    if (!$stmt->fetchColumn()) {
        responderErro('A categoria selecionada não existe.', 400);
    }

    $db->beginTransaction();
    $produtoNovo = $produtoId === null;
    if (!$produtoNovo) {
        $query = 'UPDATE produtos
                  SET nome = :nome, categoria_id = :categoria_id, preco = :preco,
                      estoque_minimo = :estoque_minimo, updated_at = NOW()';
        $params = [
            ':nome' => $nome,
            ':categoria_id' => $categoriaId,
            ':preco' => $preco,
            ':estoque_minimo' => $estoqueMinimo,
            ':id' => $produtoId
        ];
        if ($custoInformado && $custoColumnExists) {
            $query .= ', custo = :custo';
            $params[':custo'] = $custo;
        }
        $query .= ' WHERE id = :id';
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            $check = $db->prepare('SELECT id FROM produtos WHERE id = :id');
            $check->execute([':id' => $produtoId]);
            if (!$check->fetchColumn()) {
                throw new OutOfBoundsException('Produto não encontrado.');
            }
        }
    } else {
        $colunasProduto = 'nome, categoria_id, preco, estoque_minimo, estoque_atual, ativo, created_at';
        $valoresProduto = ':nome, :categoria_id, :preco, :estoque_minimo, :estoque_inicial, 1, NOW()';
        $params = [
            ':nome' => $nome,
            ':categoria_id' => $categoriaId,
            ':preco' => $preco,
            ':estoque_minimo' => $estoqueMinimo,
            ':estoque_inicial' => $estoqueInicial
        ];
        if ($custoColumnExists) {
            $colunasProduto .= ', custo';
            $valoresProduto .= ', :custo';
            $params[':custo'] = $custo;
        }
        $stmt = $db->prepare(
            'INSERT INTO produtos (' . $colunasProduto . ')
             VALUES (' . $valoresProduto . ')'
        );
        $stmt->execute($params);
        $produtoId = (int) $db->lastInsertId();

        if ($estoqueInicial > 0) {
            $stmt = $db->prepare(
                "INSERT INTO movimentacoes_estoque
                    (produto_id, tipo, quantidade, observacao, created_at)
                 VALUES (:produto_id, 'entrada', :quantidade, 'Estoque inicial', NOW())"
            );
            $stmt->execute([
                ':produto_id' => $produtoId,
                ':quantidade' => $estoqueInicial
            ]);
        }
    }

    if ($hasMenuFields) {
        $uploadProduto = $_FILES['imagem'] ?? null;
        $temUploadProduto = is_array($uploadProduto)
            && ($uploadProduto['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (
            ($imagemProdutoOrigem === 'url' && $temUploadProduto)
            || ($imagemProdutoOrigem === 'arquivo' && !$temUploadProduto)
        ) {
            throw new InvalidArgumentException('Confira a imagem selecionada para o produto.');
        }
        if ($temUploadProduto) {
            $arquivoNovo = menuPrepareUploadedImage($_FILES['imagem'], $produtoId);
        }

        $stmt = $db->prepare('SELECT imagem_url FROM produtos WHERE id = :id');
        $stmt->execute([':id' => $produtoId]);
        $imagemProdutoAtual = $stmt->fetchColumn();
        if ($imagemProdutoAtual === false) {
            throw new OutOfBoundsException('Produto não encontrado.');
        }
        $imagemProdutoUrlAlterada = $imagemProdutoUrlInformada
            && $imagemProdutoUrl !== (string) ($imagemProdutoAtual ?? '');
        $urlSelecionadaParaProduto = $imagemProdutoOrigem === 'url'
            || (!$arquivoNovo && $imagemProdutoUrlAlterada);

        $query = 'UPDATE produtos SET nome_publico = :nome_publico, descricao_publica = :descricao_publica';
        $params = [
            ':nome_publico' => $nomePublico,
            ':descricao_publica' => $descricaoPublica,
            ':id' => $produtoId
        ];
        if ($arquivoNovo) {
            $query .= ', imagem = :imagem, imagem_url = NULL';
            $params[':imagem'] = $arquivoNovo['relativo'];
        } elseif ($urlSelecionadaParaProduto) {
            $query .= ', imagem = NULL, imagem_url = :imagem_url';
            $params[':imagem_url'] = $imagemProdutoUrl === '' ? null : $imagemProdutoUrl;
        } elseif ($imagemProdutoUrlInformada) {
            $query .= ', imagem_url = :imagem_url';
            $params[':imagem_url'] = $imagemProdutoUrl === '' ? null : $imagemProdutoUrl;
        }
        $query .= ' WHERE id = :id';
        $stmt = $db->prepare($query);
        $stmt->execute($params);

        $stmt = $db->prepare('SELECT id, imagem, imagem_url FROM produto_cards WHERE produto_id = :produto_id');
        $stmt->execute([':produto_id' => $produtoId]);
        $opcoesAtuais = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $opcaoAtual) {
            $opcoesAtuais[(int) $opcaoAtual['id']] = [
                'imagem' => $opcaoAtual['imagem'],
                'imagem_url' => $opcaoAtual['imagem_url']
            ];
        }
        $idsAtuais = array_keys($opcoesAtuais);
        $idsEnviados = [];

        foreach ($opcoes as $indice => $opcao) {
            $campoImagem = 'opcao_imagem_' . $indice;
            $arquivoOpcao = null;
            $uploadOpcao = $_FILES[$campoImagem] ?? null;
            $temUpload = is_array($uploadOpcao)
                && ($uploadOpcao['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if (
                ($opcao['imagem_origem'] === 'url' && $temUpload)
                || ($opcao['imagem_origem'] === 'arquivo' && !$temUpload)
            ) {
                throw new InvalidArgumentException('Confira a imagem selecionada para a subcategoria.');
            }
            if ($temUpload) {
                $arquivoOpcao = menuPrepareUploadedImage($uploadOpcao, $produtoId);
            }
            if ($arquivoOpcao) {
                $arquivosNovosOpcoes[] = $arquivoOpcao;
            }

            if ($opcao['id'] !== null) {
                if (!array_key_exists($opcao['id'], $opcoesAtuais)) {
                    throw new RuntimeException('Uma opção não pertence a este produto.');
                }
                if (in_array($opcao['id'], $idsEnviados, true)) {
                    throw new InvalidArgumentException('Uma opção foi enviada mais de uma vez.');
                }
                $idsEnviados[] = $opcao['id'];
                $opcaoAtual = $opcoesAtuais[$opcao['id']];
                $urlOpcaoAlterada = $opcao['imagem_url_informada']
                    && $opcao['imagem_url'] !== (string) ($opcaoAtual['imagem_url'] ?? '');
                $urlSelecionadaParaOpcao = $opcao['imagem_origem'] === 'url'
                    || (!$arquivoOpcao && $urlOpcaoAlterada);
                $imagem = $opcaoAtual['imagem'];
                $imagemUrl = $opcaoAtual['imagem_url'];
                if ($arquivoOpcao) {
                    $imagem = $arquivoOpcao['relativo'];
                    $imagemUrl = null;
                } elseif ($urlSelecionadaParaOpcao) {
                    $imagem = null;
                    $imagemUrl = $opcao['imagem_url'] === '' ? null : $opcao['imagem_url'];
                } elseif ($opcao['imagem_url_informada']) {
                    $imagemUrl = $opcao['imagem_url'] === '' ? null : $opcao['imagem_url'];
                }
                $query = 'UPDATE produto_cards
                          SET nome_exibicao = :nome, descricao = :descricao, imagem = :imagem,
                              imagem_url = :imagem_url, ordem = :ordem';
                $params = [
                    ':nome' => $opcao['nome'],
                    ':descricao' => $opcao['descricao'],
                    ':imagem' => $imagem,
                    ':imagem_url' => $imagemUrl,
                    ':ordem' => $indice + 1,
                    ':id' => $opcao['id'],
                    ':produto_id' => $produtoId
                ];
                $query .= ' WHERE id = :id AND produto_id = :produto_id';
                $stmt = $db->prepare($query);
                $stmt->execute($params);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO produto_cards (produto_id, nome_exibicao, descricao, imagem, imagem_url, ordem)
                     VALUES (:produto_id, :nome, :descricao, :imagem, :imagem_url, :ordem)'
                );
                $stmt->execute([
                    ':produto_id' => $produtoId,
                    ':nome' => $opcao['nome'],
                    ':descricao' => $opcao['descricao'],
                    ':imagem' => $arquivoOpcao ? $arquivoOpcao['relativo'] : null,
                    ':imagem_url' => $arquivoOpcao && $opcao['imagem_origem'] !== 'url'
                        ? null
                        : ($opcao['imagem_url'] === '' ? null : $opcao['imagem_url']),
                    ':ordem' => $indice + 1
                ]);
            }
        }

        foreach (array_diff($idsAtuais, $idsEnviados) as $idRemovido) {
            $stmt = $db->prepare('DELETE FROM produto_cards WHERE id = :id AND produto_id = :produto_id');
            $stmt->execute([':id' => $idRemovido, ':produto_id' => $produtoId]);
        }
    }

    $db->commit();
    echo json_encode([
        'success' => true,
        'message' => $produtoNovo ? 'Produto criado com sucesso.' : 'Produto salvo com sucesso.',
        'id' => $produtoId
    ]);
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }
    if ($arquivoNovo) {
        menuRemoveManagedImage($arquivoNovo['relativo']);
    }
    foreach ($arquivosNovosOpcoes as $arquivoOpcao) {
        menuRemoveManagedImage($arquivoOpcao['relativo']);
    }
    error_log('Erro ao salvar produto: ' . $e->getMessage());
    if ($e instanceof MenuImageUploadException) {
        responderErro($e->getMessage(), 500);
    }
    if ($e instanceof InvalidArgumentException) {
        responderErro($e->getMessage(), 400);
    }
    if ($e instanceof RuntimeException && $e->getMessage() === 'Uma opção não pertence a este produto.') {
        responderErro($e->getMessage(), 400);
    }
    if ($e instanceof OutOfBoundsException && $e->getMessage() === 'Produto não encontrado.') {
        responderErro($e->getMessage(), 404);
    }
    responderErro('Não foi possível salvar o produto. Confira os dados e se as migrações do cardápio foram aplicadas.', 500);
}
