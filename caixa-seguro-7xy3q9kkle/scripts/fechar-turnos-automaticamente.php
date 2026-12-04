<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/turno-fechamento.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Não foi possível conectar ao banco para verificar o turno.');
    }

    $stmt = $db->prepare("SELECT valor FROM configuracoes_sistema WHERE chave = 'auto_close_turnos'");
    $stmt->execute();
    if ($stmt->fetchColumn() !== '1') {
        exit(0);
    }

    $db->beginTransaction();
    $stmt = $db->prepare('SELECT turno_caixa_id FROM turno_caixa_atual WHERE id = 1 FOR UPDATE');
    $stmt->execute();
    $turnoId = $stmt->fetchColumn();
    if ($turnoId === false || $turnoId === null) {
        $db->rollBack();
        exit(0);
    }

    $stmt = $db->prepare(
        "SELECT id, data_abertura, turno_configuracao_id,
                turno_hora_inicio_snapshot, turno_hora_fim_snapshot,
                auto_close_bloqueado_em
         FROM turnos_caixa
         WHERE id = ? AND status = 'aberto'
         FOR UPDATE"
    );
    $stmt->execute([(int) $turnoId]);
    $turno = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$turno || $turno['auto_close_bloqueado_em'] !== null
        || $turno['turno_configuracao_id'] === null
        || $turno['turno_hora_inicio_snapshot'] === null
        || $turno['turno_hora_fim_snapshot'] === null) {
        $db->rollBack();
        exit(0);
    }

    $timezone = new DateTimeZone('America/Sao_Paulo');
    $abertura = new DateTimeImmutable((string) $turno['data_abertura'], $timezone);
    $horaInicio = (string) $turno['turno_hora_inicio_snapshot'];
    $horaFim = (string) $turno['turno_hora_fim_snapshot'];
    $fimPrevisto = $abertura->setTime(
        (int) substr($horaFim, 0, 2),
        (int) substr($horaFim, 3, 2),
        0
    );
    $inicioMinutos = ((int) substr($horaInicio, 0, 2) * 60) + (int) substr($horaInicio, 3, 2);
    $fimMinutos = ((int) substr($horaFim, 0, 2) * 60) + (int) substr($horaFim, 3, 2);
    $aberturaMinutos = ((int) $abertura->format('H') * 60) + (int) $abertura->format('i');
    if ($fimMinutos <= $inicioMinutos && $aberturaMinutos >= $inicioMinutos) {
        $fimPrevisto = $fimPrevisto->modify('+1 day');
    }

    $stmt = $db->query('SELECT NOW()');
    $agora = new DateTimeImmutable((string) $stmt->fetchColumn(), $timezone);
    if ($agora < $fimPrevisto) {
        $db->rollBack();
        exit(0);
    }

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM comandas
         WHERE turno_caixa_id = ? AND status = 'aberta'"
    );
    $stmt->execute([(int) $turnoId]);
    if ((int) $stmt->fetchColumn() > 0) {
        $stmt = $db->prepare(
            'UPDATE turnos_caixa SET auto_close_bloqueado_em = NOW()
             WHERE id = ? AND auto_close_bloqueado_em IS NULL'
        );
        $stmt->execute([(int) $turnoId]);
        $db->commit();
        exit(0);
    }

    fecharTurnoOperacional($db, (int) $turnoId, null, true);
    $db->commit();
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Falha no fechamento automático de turno: ' . $e->getMessage());
    exit(1);
}
