<?php

declare(strict_types=1);

/**
 * POST /api/chat.php
 * Chatbot consultivo: usa o catálogo local e, quando configurado, um provedor de IA.
 *
 * Corpo: { "mensagens": [ { "papel": "user" | "assistant", "texto": "..." } ] }
 * Resposta: { "resposta": "texto", "isos": [ { "id": 1, "nome": "Ubuntu" } ] }
 *
 * Provedores de IA suportados (escolhidos pela chave presente em config/.env):
 *   - Google Gemini (GEMINI_API_KEY): tem camada gratuita, é a opção sem custo;
 *   - Anthropic Claude (ANTHROPIC_API_KEY): pago.
 * Se as duas chaves existirem, vale IA_PROVEDOR (gemini ou anthropic); sem ele, usa o Gemini.
 * As chaves ficam só no .env e são lidas aqui, no PHP; o navegador nunca as vê. Como o modelo só enxerga as ISOs do catálogo enviado no
 * prompt, ele recomenda apenas sistemas que realmente existem na biblioteca.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . '_helpers.php';

const MAX_MENSAGENS = 20;          // tamanho máximo do histórico aceito
const MAX_CARACTERES = 1000;       // tamanho máximo de cada mensagem
const LIMITE_POR_HORA = 30;        // proteção simples contra abuso (cobra-se por uso da API)

exigir_metodo_post();
$config = require __DIR__ . '/../config/config.php';

$chaveGemini = $config['GEMINI_API_KEY'] ?? '';
$chaveAnthropic = $config['ANTHROPIC_API_KEY'] ?? '';
$provedor = ($config['IA_PROVEDOR'] ?? '') !== '' ? $config['IA_PROVEDOR'] : ($chaveGemini !== '' ? 'gemini' : 'anthropic');
$chave = $provedor === 'gemini' ? $chaveGemini : $chaveAnthropic;
$usarIaRemota = in_array($provedor, ['gemini', 'anthropic'], true) && $chave !== '';

// ---- Validação do histórico recebido ----
$corpo = ler_corpo_json();
$recebidas = $corpo['mensagens'] ?? null;
if (!is_array($recebidas) || $recebidas === [] || count($recebidas) > MAX_MENSAGENS) {
    erro_json('Histórico de mensagens inválido', 400);
}

$mensagens = [];
foreach ($recebidas as $mensagem) {
    $papel = is_array($mensagem) ? ($mensagem['papel'] ?? null) : null;
    $texto = is_array($mensagem) ? validar_string($mensagem['texto'] ?? null, MAX_CARACTERES, true) : null;
    if (!in_array($papel, ['user', 'assistant'], true) || $texto === null) {
        erro_json('Mensagem inválida', 400);
    }
    $mensagens[] = ['role' => $papel, 'content' => $texto];
}

// A API exige que a conversa comece e termine com o usuário.
if ($mensagens[0]['role'] !== 'user' || $mensagens[count($mensagens) - 1]['role'] !== 'user') {
    erro_json('A conversa deve começar e terminar com uma mensagem do usuário', 400);
}

// ---- Limite de uso por visitante (sessão), aplicado somente à IA paga/externa ----
if ($usarIaRemota) {
    session_start();
    $agora = time();
    $janela = array_filter($_SESSION['chat_acessos'] ?? [], fn (int $t): bool => $t > $agora - 3600);
    if (count($janela) >= LIMITE_POR_HORA) {
        session_write_close();
        $usarIaRemota = false;
        error_log('Limite remoto de chat atingido; usando o assistente local.');
    } else {
        $janela[] = $agora;
        $_SESSION['chat_acessos'] = array_values($janela);
        session_write_close();
    }
}

try {
    $conexao = obter_conexao_api();
    $catalogo = $conexao->query(consulta_base_iso() . ' ORDER BY so.nome ASC')->fetchAll();
} catch (Throwable $erro) {
    error_log('Falha ao carregar catálogo para o chat: ' . $erro->getMessage());
    erro_json('Erro interno', 500);
}

// ---- Prompt do sistema: papel do assistente + catálogo do banco ----
$linhas = [];
$idsValidos = [];
foreach ($catalogo as $linha) {
    $iso = normalizar_iso($linha);
    $idsValidos[$iso['id']] = $iso['nome'];
    $linhas[] = sprintf(
        '[id %d] %s (%s, %s, %d MB) | RAM mínima %d MB, recomendada %d MB | processador a partir de %.2f GHz e %dª geração | disco %d GB | %s',
        $iso['id'], $iso['nome'], $iso['versao'], $iso['arquitetura'], $iso['tamanho_mb'],
        $iso['ram_min_mb'], $iso['ram_rec_mb'], $iso['cpu_ghz_min'], $iso['geracao_cpu_min'],
        $iso['armazenamento_min_gb'], $iso['leve'] ? 'sistema leve' : 'sistema comum'
    );
}

$sistema = "Você é o assistente da Biblioteca Archive, um site que ajuda pessoas leigas a reaproveitar computadores antigos instalando um sistema operacional compatível, reduzindo o lixo eletrônico.\n"
    . "Regras:\n"
    . "- Responda sempre em português do Brasil, com frases curtas e sem jargão e sem formatação markdown (não use asteriscos nem listas com símbolos); explique termos técnicos quando usá-los.\n"
    . "- Seu papel é consultivo: pergunte o que faltar sobre o computador (memória RAM, processador e sua geração/clock, espaço de armazenamento) e para que ele será usado. Faça uma ou duas perguntas por vez, mas assim que souber a RAM e o processador, já recomende (não peça detalhes que não mudam a recomendação, como preferência visual).\n"
    . "- Recomende somente ISOs da lista abaixo, comparando o hardware do usuário com os requisitos. Nunca invente sistemas, versões ou requisitos.\n"
    . "- Ao recomendar uma ISO, escreva o nome e coloque logo depois o marcador exatamente neste formato, com o número do id da lista: [[iso:33]] (use somente \"iso:\", nunca \"id:\") (o site transforma isso em botão de download).\n"
    . "- Se nenhuma ISO servir, explique o motivo com honestidade. Não dê links de download: o site libera o arquivo depois de um formulário.\n"
    . "- Responda também dúvidas simples sobre o que é uma ISO e como instalar (gravar em pendrive e iniciar o computador por ele), sem sair desse tema.\n\n"
    . "ISOs disponíveis na biblioteca:\n" . implode("\n", $linhas);

function normalizar_texto_chat(string $texto): string
{
    $texto = strtr($texto, [
        'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c',
        'Á' => 'a', 'À' => 'a', 'Ã' => 'a', 'Â' => 'a', 'Ä' => 'a',
        'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'Ó' => 'o', 'Ò' => 'o', 'Õ' => 'o', 'Ô' => 'o', 'Ö' => 'o',
        'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u', 'Ç' => 'c',
    ]);

    return strtolower($texto);
}

/**
 * Resposta de contingência sem dependência de chaves ou serviços externos.
 * Recomenda somente itens do catálogo e respeita os requisitos cadastrados.
 */
function responder_localmente(array $mensagens, array $catalogo): array
{
    $textoUsuario = implode("\n", array_column(
        array_values(array_filter($mensagens, fn (array $mensagem): bool => $mensagem['role'] === 'user')),
        'content'
    ));
    $textoNormalizado = normalizar_texto_chat($textoUsuario);

    if (preg_match('/\b(o que e|que e|significa)\b.*\biso\b|\biso\b.*\b(o que e|que e|significa)\b/', $textoNormalizado)) {
        return [
            'resposta' => 'Uma ISO é um arquivo que contém a cópia de um sistema operacional. Você pode gravá-la em um pendrive com um programa apropriado e iniciar o computador pelo pendrive para instalar o sistema.',
            'isos' => [],
        ];
    }

    if (preg_match('/\b(instalar|instalacao|pendrive|boot|iniciar pelo usb)\b/', $textoNormalizado)
        && !preg_match('/\b(ram|memoria|ghz|mhz|geracao|processador|intel|ryzen|amd)\b/', $textoNormalizado)) {
        return [
            'resposta' => 'Para instalar, baixe a ISO escolhida, use um programa de gravação de imagens para preparar um pendrive (isso apaga o conteúdo dele) e reinicie o computador iniciando pelo USB. Antes, faça cópia dos arquivos importantes.',
            'isos' => [],
        ];
    }

    $ramMb = null;
    if (preg_match('/(?:ram|memoria)(?:\s+(?:e\s+)?de)?\s*(\d+(?:[.,]\d+)?)\s*(gb|giga(?:bytes?)?|mb|mega(?:bytes?)?)/', $textoNormalizado, $ramMatch)
        || preg_match('/(\d+(?:[.,]\d+)?)\s*(gb|giga(?:bytes?)?|mb|mega(?:bytes?)?)\s*(?:de\s*)?(?:ram|memoria)/', $textoNormalizado, $ramMatch)) {
        $ramValor = (float) str_replace(',', '.', $ramMatch[1]);
        $ramMb = (int) round($ramValor * (in_array($ramMatch[2], ['gb', 'giga', 'gigabyte', 'gigabytes'], true) ? 1024 : 1));
    }

    $ghz = null;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(ghz|mhz)\b/', $textoNormalizado, $clockMatch)) {
        $clock = (float) str_replace(',', '.', $clockMatch[1]);
        $ghz = $clockMatch[2] === 'mhz' ? $clock / 1000 : $clock;
    }

    $geracao = null;
    if (preg_match('/(\d{1,2})\s*(?:a|ª)?\s*geracao\b/', $textoNormalizado, $geracaoMatch)) {
        $geracao = (int) $geracaoMatch[1];
    } elseif (preg_match('/\bgeracao\s*(?:de\s*)?(\d{1,2})\b/', $textoNormalizado, $geracaoMatch)) {
        $geracao = (int) $geracaoMatch[1];
    } elseif (preg_match('/\bi[3579]\s*[- ]?\s*(\d{4,5})[a-z]?\b/', $textoNormalizado, $cpuMatch)) {
        $digitos = $cpuMatch[1];
        $geracao = (int) (strlen($digitos) === 5 ? substr($digitos, 0, 2) : $digitos[0]);
    } elseif (preg_match('/\bryzen\s*[3579]\s+(\d{4})[a-z]?\b/', $textoNormalizado, $cpuMatch)) {
        $geracao = (int) $cpuMatch[1][0];
    }

    $faltando = [];
    if ($ramMb === null) {
        $faltando[] = 'quantos GB de memória RAM o computador tem';
    }
    if ($ghz === null) {
        $faltando[] = 'a velocidade do processador em GHz ou MHz';
    }
    if ($geracao === null) {
        $faltando[] = 'a geração do processador (por exemplo, 4ª geração)';
    }

    if ($faltando !== []) {
        return [
            'resposta' => 'Para recomendar com segurança, me informe ' . implode(' e ', $faltando) . '. Se não souber a geração, diga o modelo completo do processador, por exemplo Intel Core i5-4200U.',
            'isos' => [],
        ];
    }

    if ($ramMb < 64 || $ramMb > 1048576 || $ghz < 0.1 || $ghz > 10 || $geracao < 1 || $geracao > 30) {
        return [
            'resposta' => 'Um dos valores parece fora do esperado. Confira se a memória está em GB ou MB, o clock em GHz ou MHz e a geração entre 1 e 30.',
            'isos' => [],
        ];
    }

    $compativeis = [];
    foreach ($catalogo as $linha) {
        $iso = normalizar_iso($linha);
        if (
            $iso['arquitetura'] !== 'arm64'
            && $iso['download_disponivel']
            && $iso['ram_min_mb'] <= $ramMb
            && $iso['cpu_ghz_min'] <= $ghz
            && $iso['geracao_cpu_min'] <= $geracao
        ) {
            $iso['nivel'] = $iso['ram_rec_mb'] <= $ramMb ? 'ideal' : 'minimo';
            $compativeis[] = $iso;
        }
    }

    usort($compativeis, static function (array $a, array $b): int {
        return ($b['nivel'] === 'ideal') <=> ($a['nivel'] === 'ideal')
            ?: $b['ram_rec_mb'] <=> $a['ram_rec_mb']
            ?: strcmp($a['nome'], $b['nome']);
    });
    $compativeis = array_slice($compativeis, 0, 5);

    if ($compativeis === []) {
        return [
            'resposta' => 'Com esses dados, não encontrei um sistema do catálogo que atenda aos requisitos mínimos cadastrados. Confira a memória, a velocidade e a geração informadas; posso ajudar a verificar esses dados.',
            'isos' => [],
        ];
    }

    $recomendadas = array_map(
        static fn (array $iso): array => ['id' => $iso['id'], 'nome' => $iso['nome']],
        $compativeis
    );
    $nomes = array_map(
        static fn (array $iso): string => $iso['nome'] . ($iso['nivel'] === 'ideal' ? ' (compatibilidade ideal)' : ' (atende ao mínimo)'),
        $compativeis
    );

    return [
        'resposta' => 'Com ' . number_format($ramMb / 1024, 1, ',', '.') . ' GB de RAM, processador de '
            . number_format($ghz, 2, ',', '.') . ' GHz e geração ' . $geracao
            . ', estas opções do catálogo são compatíveis: ' . implode(', ', $nomes) . '. Confira também os requisitos e o espaço em disco antes de instalar.',
        'isos' => $recomendadas,
    ];
}

// ---- Chamada à API de IA ----
/**
 * Envia uma requisição POST em JSON e devolve [status HTTP, corpo decodificado].
 * Usa streams do PHP (file_get_contents) em vez de cURL, para não depender de extensão extra no XAMPP.
 */
function enviar_json(string $url, array $cabecalhos, array $corpo): array
{
    $json = json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return [0, []];
    }

    $contexto = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => array_merge(['content-type: application/json'], $cabecalhos),
        'content' => $json,
        'timeout' => 8,
        'ignore_errors' => true, // devolve o corpo mesmo em respostas 4xx/5xx, para podermos registrar o erro
    ]]);
    $retorno = @file_get_contents($url, false, $contexto);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    $decodificado = is_string($retorno) ? json_decode($retorno, true) : null;
    if ($status !== 200) {
        error_log('Falha na API da IA (HTTP ' . $status . ').');
    }

    return [$status, is_array($decodificado) ? $decodificado : []];
}

$texto = '';
$status = 0;
if ($usarIaRemota) {
    try {
        if ($provedor === 'gemini') {
            // Gemini: o histórico usa os papéis "user" e "model", e o prompt vai em systemInstruction.
            $modelo = ($config['GEMINI_MODEL'] ?? '') !== '' ? $config['GEMINI_MODEL'] : 'gemini-flash-lite-latest';
            $url = $config['GEMINI_API_URL'] ?? "https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent";
            [$status, $resposta] = enviar_json($url, ['x-goog-api-key: ' . $chave], [
                'systemInstruction' => ['parts' => [['text' => $sistema]]],
                'contents' => array_map(fn (array $m): array => [
                    'role' => $m['role'] === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => $m['content']]],
                ], $mensagens),
                'generationConfig' => ['maxOutputTokens' => 1024],
            ]);
            $partes = $resposta['candidates'][0]['content']['parts'] ?? [];
            $texto = is_array($partes) ? implode('', array_map(fn ($p) => $p['text'] ?? '', $partes)) : '';
        } else {
            $url = $config['ANTHROPIC_API_URL'] ?? 'https://api.anthropic.com/v1/messages';
            [$status, $resposta] = enviar_json($url, ['x-api-key: ' . $chave, 'anthropic-version: 2023-06-01'], [
                'model' => ($config['ANTHROPIC_MODEL'] ?? '') !== '' ? $config['ANTHROPIC_MODEL'] : 'claude-haiku-4-5',
                'max_tokens' => 700,
                'system' => $sistema,
                'messages' => $mensagens,
            ]);
            $texto = $resposta['content'][0]['text'] ?? '';
        }
    } catch (Throwable $erro) {
        error_log('Falha inesperada na integração da IA: ' . $erro->getMessage());
        $texto = '';
    }
}

if (($usarIaRemota && $status !== 200) || !is_string($texto) || trim($texto) === '') {
    if ($usarIaRemota) {
        error_log('Usando o assistente local após falha do provedor remoto.');
    }
    $resultadoLocal = responder_localmente($mensagens, $catalogo);
    responder_json($resultadoLocal);
}

// ---- Extrai os marcadores [[iso:ID]]: só valem ids que existem no catálogo ----
$isos = [];
$texto = preg_replace_callback('/\s*\[\[(?:iso|id):\s*(\d+)\]\]/i', function (array $m) use ($idsValidos, &$isos): string {
    $id = (int) $m[1];
    if (isset($idsValidos[$id]) && !isset($isos[$id])) {
        $isos[$id] = ['id' => $id, 'nome' => $idsValidos[$id]];
    }

    return '';
}, $texto);

responder_json(['resposta' => trim($texto), 'isos' => array_values($isos)]);
