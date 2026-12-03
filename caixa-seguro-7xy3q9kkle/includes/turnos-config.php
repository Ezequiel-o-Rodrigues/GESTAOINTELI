<?php

function carregarTurnosConfigurados(PDO $db): array
{
    $stmt = $db->query(
        "SELECT id, nome, TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio,
                TIME_FORMAT(hora_fim, '%H:%i') AS hora_fim
         FROM turnos_configurados
         ORDER BY hora_inicio, id"
    );
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function horaAtualTurnos(PDO $db): string
{
    $stmt = $db->query("SELECT TIME_FORMAT(NOW(), '%H:%i:%s')");
    $hora = $stmt->fetchColumn();
    if (!is_string($hora) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $hora)) {
        throw new RuntimeException('Não foi possível determinar o horário atual do restaurante.');
    }
    return $hora;
}

function minutoDoDiaTurno(string $hora): int
{
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $hora)) {
        throw new InvalidArgumentException('Informe horários válidos no formato HH:MM.');
    }
    return ((int) substr($hora, 0, 2) * 60) + (int) substr($hora, 3, 2);
}

function encontrarTurnoConfigurado(array $turnos, string $horaAtual): ?array
{
    $minutoAtual = minutoDoDiaTurno($horaAtual);
    foreach ($turnos as $turno) {
        $inicio = minutoDoDiaTurno((string) $turno['hora_inicio']);
        $fim = minutoDoDiaTurno((string) $turno['hora_fim']);
        $estaNoHorario = $fim > $inicio
            ? $minutoAtual >= $inicio && $minutoAtual < $fim
            : $minutoAtual >= $inicio || $minutoAtual < $fim;
        if ($estaNoHorario) {
            return $turno;
        }
    }
    return null;
}

function normalizarTurnosConfigurados(array $turnos): array
{
    if (!$turnos) {
        throw new InvalidArgumentException('Cadastre ao menos um turno.');
    }

    $normalizados = [];
    $idsRecebidos = [];
    foreach ($turnos as $turno) {
        if (!is_array($turno)) {
            throw new InvalidArgumentException('Os dados de um turno são inválidos.');
        }
        foreach (['nome', 'hora_inicio', 'hora_fim', 'id'] as $field) {
            if (isset($turno[$field]) && !is_scalar($turno[$field])) {
                throw new InvalidArgumentException('Os dados de um turno são inválidos.');
            }
        }
        $nome = trim((string) ($turno['nome'] ?? ''));
        $inicio = trim((string) ($turno['hora_inicio'] ?? ''));
        $fim = trim((string) ($turno['hora_fim'] ?? ''));
        $idRaw = trim((string) ($turno['id'] ?? ''));
        if ($nome === '' || preg_match('/^.{1,80}$/u', $nome) !== 1) {
            throw new InvalidArgumentException('Informe um nome de até 80 caracteres para cada turno.');
        }
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $inicio)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $fim)) {
            throw new InvalidArgumentException('Informe horários válidos no formato HH:MM.');
        }
        if ($inicio === $fim) {
            throw new InvalidArgumentException('O início e o fim de um turno não podem ser iguais.');
        }
        $id = null;
        if ($idRaw !== '') {
            $id = filter_var($idRaw, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('Identificador de turno inválido.');
            }
            if (isset($idsRecebidos[$id])) {
                throw new InvalidArgumentException('O mesmo turno foi enviado mais de uma vez.');
            }
            $idsRecebidos[$id] = true;
        }
        $normalizados[] = [
            'id' => $id,
            'nome' => $nome,
            'hora_inicio' => $inicio,
            'hora_fim' => $fim
        ];
    }

    for ($i = 0; $i < count($normalizados); $i++) {
        $inicioA = minutoDoDiaTurno($normalizados[$i]['hora_inicio']);
        $fimA = minutoDoDiaTurno($normalizados[$i]['hora_fim']);
        if ($fimA <= $inicioA) {
            $fimA += 1440;
        }
        for ($j = $i + 1; $j < count($normalizados); $j++) {
            $inicioB = minutoDoDiaTurno($normalizados[$j]['hora_inicio']);
            $fimB = minutoDoDiaTurno($normalizados[$j]['hora_fim']);
            if ($fimB <= $inicioB) {
                $fimB += 1440;
            }
            foreach ([-1440, 0, 1440] as $deslocamento) {
                $inicioComparado = $inicioB + $deslocamento;
                $fimComparado = $fimB + $deslocamento;
                if (max($inicioA, $inicioComparado) < min($fimA, $fimComparado)) {
                    throw new InvalidArgumentException(
                        'Os horários dos turnos "' . $normalizados[$i]['nome'] . '" e "'
                        . $normalizados[$j]['nome'] . '" se sobrepõem.'
                    );
                }
            }
        }
    }

    return $normalizados;
}
