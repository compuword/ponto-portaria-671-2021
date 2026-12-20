<?php
declare(strict_types=1);
/**
 * Exporta o espelho de ponto do mes para a contabilidade ler pelo ERP (app_novo).
 * Gera PONTO_CONTAB_DIR/AAAA-MM/ (padrao /var/lib/ponto-contabilidade) com:
 *   espelhos_AAAA-MM.pdf / .xlsx / .csv  (todos os colaboradores, os mesmos arquivos da tela "Relatorio" do admin),
 *   colaborador_<id>.pdf                 (um por colaborador, para enviar a cada um),
 *   indice.json                          (lista dos arquivos com tamanho e SHA-256, totais e situacao do aceite).
 * O ERP so le: confere o SHA-256 de cada arquivo com o indice antes de entregar e registra quem baixou.
 * O indice nao traz CPF, PIS nem IP (os arquivos trazem CPF/PIS, como o espelho impresso).
 *
 * Uso (linha de comando, como o usuario do PHP-FPM do ponto):
 *   php bin/exporta_contabilidade.php [AAAA-MM ...] [--forcar] [--simular]
 *   sem competencia: mes anterior e mes atual. --forcar: gera mesmo sem mudanca. --simular: so conta, nao grava nada.
 * Colaboradores do mes: ativos, mais os desligados no mes ou depois (rescisao), sem os admitidos depois do mes.
 * So regera quando o conteudo muda (impressao digital dos espelhos e aceites em indice.json: fonte_sha256).
 * Troca a pasta do mes de uma vez (gera em .tmp-*, depois renomeia), para o ERP nunca ver um mes pela metade.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require __DIR__ . '/../config.php';
require __DIR__ . '/../apuracao.php';
require __DIR__ . '/../espelho.php';
require __DIR__ . '/../xlsx.php';
require __DIR__ . '/../pdf.php';
require __DIR__ . '/../espelho_saida.php';
require __DIR__ . '/../espelho_pdf.php';

const CONTAB_FORMATO = 1;
const CONTAB_EMITIDO_POR = 'Exportação automática para a contabilidade';

umask(0027);
$destino = rtrim(getenv('PONTO_CONTAB_DIR') ?: '/var/lib/ponto-contabilidade', '/');
$forcar = in_array('--forcar', $argv, true);
$simular = in_array('--simular', $argv, true);
$fuso = ponto_fuso_ou_padrao(null);
$agora = ponto_agora_local($fuso);

$competencias = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '-')));
foreach ($competencias as $c) {
    if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $c)) {
        fwrite(STDERR, "competencia invalida: use AAAA-MM\n");
        exit(2);
    }
}
if ($competencias === []) {
    $competencias = [$agora->modify('first day of last month')->format('Y-m'), $agora->format('Y-m')];
}
if (!ponto_tem_espelho()) {
    fwrite(STDERR, "banco sem a migracao do espelho (003): nada exportado\n");
    exit(2);
}
if (!$simular && !is_dir($destino)) {
    fwrite(STDERR, "pasta de destino inexistente: $destino\n");
    exit(2);
}

/** Apaga uma pasta gerada por este script (so arquivos soltos dentro dela). */
function contab_apagar_pasta(string $pasta): void
{
    foreach (glob($pasta . '/*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($pasta);
}

/** Totais do espelho como {rotulo: texto}, na ordem das colunas (sem Data/TOTAIS e sem os vazios). */
function contab_totais(array $e): array
{
    $saida = [];
    $celulas = ponto_espelho_totais_celulas($e);
    foreach (ponto_espelho_colunas() as $i => $rotulo) {
        $valor = (string)($celulas[$i] ?? '');
        if ($i > 0 && $valor !== '') {
            $saida[$rotulo] = $valor;
        }
    }
    return $saida;
}

/** Situacao do aceite sem IP nem plataforma. */
function contab_aceite(?array $a): array
{
    if ($a === null) {
        return ['situacao' => 'pendente', 'aceito_em' => null, 'protocolo' => null];
    }
    return [
        'situacao' => !empty($a['alterado_depois']) ? 'aceito_desatualizado' : 'aceito',
        'aceito_em' => $a['aceito_em'],
        'protocolo' => $a['protocolo'],
    ];
}

// uma rodada por vez (timer e execucao manual); restos de rodada interrompida (mais de 1 hora) saem
if (!$simular) {
    $trava = fopen($destino . '/.trava', 'c');
    if ($trava === false || !flock($trava, LOCK_EX | LOCK_NB)) {
        echo "outra exportacao em andamento; nada feito\n";
        exit(0);
    }
    foreach (glob($destino . '/.{tmp,old}-*', GLOB_BRACE) ?: [] as $resto) {
        if (is_dir($resto) && filemtime($resto) < time() - 3600) {
            contab_apagar_pasta($resto);
        }
    }
}

$erros = 0;
foreach ($competencias as $comp) {
    $tmp = null;
    try {
        [$ano, $mes] = array_map('intval', explode('-', $comp));
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = (new DateTimeImmutable($ini))->modify('last day of this month')->format('Y-m-d');
        $stmt = ponto_db()->prepare(
            'SELECT id, login FROM dbo.funcionarios
             WHERE (ativo = 1 OR (data_desligamento IS NOT NULL AND data_desligamento >= ?))
               AND (data_admissao IS NULL OR data_admissao <= ?)
             ORDER BY nome'
        );
        $stmt->execute([$ini, $fim]);
        $logins = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $stmt = null;

        $espelhos = [];
        foreach (array_keys($logins) as $id) {
            $e = ponto_espelho((int)$id, $ano, $mes);
            if ($e !== null) {
                $espelhos[] = $e;
            }
        }
        if ($espelhos === []) {
            echo "$comp: nenhum colaborador no mes; nada gerado\n";
            continue;
        }

        $colaboradores = [];
        foreach ($espelhos as $e) {
            $id = (int)$e['funcionario']['id'];
            $colaboradores[] = [
                'funcionario_id' => $id,
                'login' => (string)$logins[$id],
                'nome' => $e['funcionario']['nome'],
                'cargo' => $e['funcionario']['cargo'],
                'equipe' => $e['funcionario']['equipe'],
                'sem_turno' => (bool)$e['sem_turno'],
                'totais' => contab_totais($e),
                'aceite' => contab_aceite($e['aceite']),
                'arquivo_pdf' => 'colaborador_' . $id . '.pdf',
            ];
        }
        $empresa = ['razao_social' => (string)$espelhos[0]['empresa']['razao_social'], 'cnpj' => (string)$espelhos[0]['empresa']['cnpj']];
        $fonte = hash('sha256', json_encode([
            CONTAB_FORMATO, $comp, $empresa, $colaboradores,
            array_map(static fn(array $e): string => $e['hash'], $espelhos),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $aceites = count(array_filter($colaboradores, static fn(array $c): bool => $c['aceite']['situacao'] === 'aceito'));
        $resumo = sprintf('%d colaborador(es), %d aceite(s) em dia', count($colaboradores), $aceites);

        $final = $destino . '/' . $comp;
        $anterior = is_file($final . '/indice.json') ? json_decode((string)file_get_contents($final . '/indice.json'), true) : null;
        if (!$forcar && is_array($anterior) && ($anterior['fonte_sha256'] ?? '') === $fonte) {
            echo "$comp: sem mudanca ($resumo)\n";
            continue;
        }
        if ($simular) {
            echo "$comp: geraria ($resumo)\n";
            continue;
        }

        $tmp = $destino . '/.tmp-' . $comp . '-' . getmypid();
        if (!mkdir($tmp, 0750)) { // o bit de grupo (setgid) vem da pasta-mae; o systemd bloqueia pedi-lo aqui
            throw new RuntimeException('nao criou a pasta temporaria');
        }
        $emitido_em = ponto_agora_local($fuso)->format('d/m/Y H:i');
        $arquivos = [];
        $gravar = static function (string $nome, string $tipo, string $conteudo, ?int $fid = null) use ($tmp, &$arquivos): void {
            if (file_put_contents($tmp . '/' . $nome, $conteudo) !== strlen($conteudo)) {
                throw new RuntimeException('falha ao gravar ' . $nome);
            }
            $item = ['nome' => $nome, 'tipo' => $tipo, 'bytes' => strlen($conteudo), 'sha256' => hash('sha256', $conteudo)];
            if ($fid !== null) {
                $item['funcionario_id'] = $fid;
            }
            $arquivos[] = $item;
        };
        $gravar("espelhos_$comp.pdf", 'pdf_todos', ponto_pdf_espelhos($espelhos, CONTAB_EMITIDO_POR, $emitido_em));
        $xlsx = $tmp . "/espelhos_$comp.xlsx.tmp";
        ponto_espelho_xlsx($xlsx, $espelhos, CONTAB_EMITIDO_POR, $emitido_em);
        $conteudo = (string)file_get_contents($xlsx);
        unlink($xlsx);
        $gravar("espelhos_$comp.xlsx", 'xlsx_todos', $conteudo);
        $csv = "\xEF\xBB\xBF"; // BOM: o Excel abre a acentuacao certa (igual a tela de relatorio)
        foreach (ponto_espelho_csv_linhas($espelhos) as $linha) {
            $csv .= implode(';', array_map(static fn($c) => str_replace([';', "\r", "\n"], [',', ' ', ' '], (string)$c), $linha)) . "\r\n";
        }
        $gravar("espelhos_$comp.csv", 'csv_todos', $csv);
        foreach ($espelhos as $e) {
            $id = (int)$e['funcionario']['id'];
            $gravar('colaborador_' . $id . '.pdf', 'pdf_colaborador', ponto_pdf_espelhos([$e], CONTAB_EMITIDO_POR, $emitido_em), $id);
        }
        $indice = [
            'versao' => CONTAB_FORMATO,
            'competencia' => $comp,
            'gerado_em' => ponto_agora_local($fuso)->format(DATE_ATOM),
            'empresa' => $empresa,
            'arquivos' => $arquivos,
            'colaboradores' => $colaboradores,
            'fonte_sha256' => $fonte,
        ];
        $json = json_encode($indice, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp . '/indice.json', $json) !== strlen($json)) {
            throw new RuntimeException('falha ao gravar indice.json');
        }

        $velha = null;
        if (is_dir($final)) {
            $velha = $destino . '/.old-' . $comp . '-' . getmypid();
            if (!rename($final, $velha)) {
                throw new RuntimeException('nao renomeou a pasta anterior');
            }
        }
        if (!rename($tmp, $final)) {
            if ($velha !== null) {
                rename($velha, $final);
            }
            throw new RuntimeException('nao publicou a pasta nova');
        }
        $tmp = null;
        if ($velha !== null) {
            contab_apagar_pasta($velha);
        }
        ponto_log(null, 'exportou_espelho', sprintf('contabilidade %s (%d colaborador(es)) %s', $comp, count($colaboradores), (string)gethostname()));
        echo "$comp: gerado ($resumo; " . count($arquivos) . " arquivos)\n";
    } catch (Throwable $t) {
        $erros++;
        if ($tmp !== null && is_dir($tmp)) {
            contab_apagar_pasta($tmp);
        }
        fwrite(STDERR, "$comp: ERRO " . get_class($t) . ': ' . $t->getMessage() . "\n");
    }
}
exit($erros > 0 ? 1 : 0);
