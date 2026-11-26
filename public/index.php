<?php
declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo');

// Usa o mês da URL quando ele é válido; caso contrário, mostra o mês atual.
$requestedCalendarMonth = $_GET['month'] ?? null;
$calendarMonth = date('Y-m');

if (is_string($requestedCalendarMonth) && preg_match('/^\d{4}-\d{2}$/', $requestedCalendarMonth) === 1) {
    $year = (int) substr($requestedCalendarMonth, 0, 4);
    $month = (int) substr($requestedCalendarMonth, 5, 2);

    if (checkdate($month, 1, $year)) {
        $calendarMonth = $requestedCalendarMonth;
    }
}

session_start();

// Helpers compartilhados pela validação dos formulários e pela resposta HTML.
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function firstLetter(string $value): string
{
    preg_match('/^\X/u', $value, $matches);

    return strtoupper($matches[0] ?? '?');
}

function postString(string $key, string $label, int $maxLength): string
{
    $rawValue = $_POST[$key] ?? null;

    if (!is_string($rawValue)) {
        throw new InvalidArgumentException("Informe {$label}.");
    }

    $value = trim($rawValue);

    if ($value === '') {
        throw new InvalidArgumentException("Informe {$label}.");
    }

    if (strlen($value) > $maxLength) {
        throw new InvalidArgumentException("O campo {$label} excede o limite permitido.");
    }

    return $value;
}

function postDateTime(): string
{
    $value = postString('date_time', 'a data e o horário', 16);
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);

    if ($dateTime === false || $dateTime->format('Y-m-d\TH:i') !== $value) {
        throw new InvalidArgumentException('Informe uma data e um horário válidos.');
    }

    return $value;
}

function redirectToAgenda(string $calendarMonth): never
{
    header('Location: /?month=' . rawurlencode($calendarMonth), true, 303);
    exit;
}

function showDatabaseSetupError(string $message): never
{
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    exit(
        '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>Configuração do MongoDB</title><body style="font:16px Segoe UI,sans-serif;max-width:680px;margin:12vh auto;padding:24px;color:#17213a">'
        . '<h1>Conecte o Meu Tempo ao MongoDB</h1><p>' . e($message) . '</p>'
        . '<p>Veja o passo a passo no arquivo README.md.</p></body></html>'
    );
}

// Lê o .env sem biblioteca externa e aceita somente as opções usadas pelo app.
function readLocalConfiguration(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);

    if ($lines === false) {
        throw new RuntimeException('Não foi possível ler o arquivo .env.');
    }

    $configuration = [];

    foreach ($lines as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $separator = strpos($line, '=');

        if ($separator === false) {
            throw new RuntimeException('Há uma configuração inválida no arquivo .env.');
        }

        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));

        if (!in_array($key, ['MONGODB_URI', 'MONGODB_DATABASE'], true)) {
            throw new RuntimeException('O arquivo .env contém uma variável não reconhecida.');
        }

        if (strlen($value) >= 2 && $value[0] === $value[strlen($value) - 1] && ($value[0] === '"' || $value[0] === "'")) {
            $value = substr($value, 1, -1);
        }

        $configuration[$key] = $value;
    }

    return $configuration;
}

// Carrega as dependências e conecta ao banco antes de processar a página.
$projectRoot = dirname(__DIR__);
$autoloadPath = $projectRoot . '/vendor/autoload.php';

if (!is_file($autoloadPath)) {
    showDatabaseSetupError('As dependências do MongoDB não estão instaladas. Execute composer install na pasta do projeto.');
}

require_once $autoloadPath;
require_once $projectRoot . '/src/MongoDocumentStore.php';

if (!extension_loaded('mongodb')) {
    showDatabaseSetupError('A extensão mongodb do PHP não está habilitada. Consulte a seção de instalação do README.md.');
}

try {
    $localConfiguration = readLocalConfiguration($projectRoot . '/.env');
} catch (RuntimeException $exception) {
    showDatabaseSetupError($exception->getMessage());
}

$environmentUri = getenv('MONGODB_URI');
// Variáveis do sistema têm prioridade; o arquivo .env serve como configuração local.
$mongoUri = is_string($environmentUri) && $environmentUri !== ''
    ? $environmentUri
    : ($localConfiguration['MONGODB_URI'] ?? '');
$environmentDatabase = getenv('MONGODB_DATABASE');
$databaseName = is_string($environmentDatabase) && $environmentDatabase !== ''
    ? $environmentDatabase
    : ($localConfiguration['MONGODB_DATABASE'] ?? 'agenda');

if ($mongoUri === '') {
    showDatabaseSetupError('Configure MONGODB_URI no arquivo .env usando a connection string do seu cluster MongoDB Atlas.');
}

if (!preg_match('/^[A-Za-z0-9_-]+$/', $databaseName)) {
    showDatabaseSetupError('MONGODB_DATABASE deve conter apenas letras, números, hífen ou sublinhado.');
}

try {
    $client = new MongoDB\Client($mongoUri);
    $client->selectDatabase($databaseName)->command(['ping' => 1])->toArray();
    $storage = new MongoDocumentStore($client, $databaseName);
} catch (MongoDB\Driver\Exception\Exception | MongoDB\Exception\Exception $exception) {
    error_log('MongoDB connection failed: ' . get_class($exception));
    showDatabaseSetupError('Não foi possível conectar ao MongoDB. Confira a URI, o usuário do banco e a liberação do seu IP no Atlas.');
}

// O token protege as operações dos formulários contra envios externos.
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Processa as ações do formulário e redireciona para evitar reenvio ao atualizar.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Sua sessão expirou. Atualize a página e tente novamente.'];
        redirectToAgenda($calendarMonth);
    }

    try {
        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new InvalidArgumentException('A ação solicitada não é válida.');
        }

        switch ($action) {
            case 'create':
                $storage->create(
                    postDateTime(),
                    postString('title', 'o título', 160),
                    postString('description', 'a descrição', 2000)
                );
                $message = 'Compromisso cadastrado com sucesso.';
                break;

            case 'update':
                $storage->update(
                    postString('appointment_id', 'o compromisso', 32),
                    postDateTime(),
                    postString('title', 'o título', 160),
                    postString('description', 'a descrição', 2000)
                );
                $message = 'Compromisso atualizado com sucesso.';
                break;

            case 'add_person':
                $storage->addPerson(
                    postString('appointment_id', 'o compromisso', 32),
                    postString('person_name', 'o nome da pessoa', 120)
                );
                $message = 'Pessoa adicionada ao compromisso.';
                break;

            case 'remove_person':
                $storage->removePerson(
                    postString('appointment_id', 'o compromisso', 32),
                    postString('person_id', 'a pessoa', 32)
                );
                $message = 'Pessoa removida do compromisso.';
                break;

            case 'delete':
                $storage->delete(postString('appointment_id', 'o compromisso', 32));
                $message = 'Compromisso excluído.';
                break;

            default:
                throw new InvalidArgumentException('A ação solicitada não é válida.');
        }

        $_SESSION['flash'] = ['type' => 'success', 'message' => $message];
    } catch (InvalidArgumentException | DomainException $exception) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => $exception->getMessage()];
    } catch (MongoDB\Driver\Exception\Exception | MongoDB\Exception\Exception $exception) {
        error_log('MongoDB write failed: ' . get_class($exception));
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Falha ao salvar no MongoDB. Verifique a conexão e tente novamente.'];
    } catch (RuntimeException $exception) {
        error_log('Application write failed: ' . get_class($exception));
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Não foi possível salvar os dados no MongoDB.'];
    }

    redirectToAgenda($calendarMonth);
}

try {
    $appointments = $storage->all();
} catch (MongoDB\Driver\Exception\Exception | MongoDB\Exception\Exception $exception) {
    error_log('MongoDB read failed: ' . get_class($exception));
    showDatabaseSetupError('A conexão com o MongoDB foi interrompida. Confira o cluster e tente novamente.');
}

// Ordena a agenda e separa os compromissos do mês para montar o calendário.
usort($appointments, static fn (array $first, array $second): int => strcmp($first['date_time'], $second['date_time']));
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$upcomingCount = count(array_filter(
    $appointments,
    static fn (array $appointment): bool => $appointment['date_time'] >= date('Y-m-d\TH:i')
));
$monthNames = [
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
];
$monthAbbreviations = [
    'Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun',
    'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez',
];
$weekdayNames = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
$monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $calendarMonth . '-01');
$monthEnd = $monthStart->modify('last day of this month');
// A grade começa na segunda-feira e termina no domingo para completar as semanas.
$calendarStart = $monthStart->modify('-' . ((int) $monthStart->format('N') - 1) . ' days');
$calendarEnd = $monthEnd->modify('+' . (7 - (int) $monthEnd->format('N')) . ' days');
$previousMonth = $monthStart->modify('-1 month')->format('Y-m');
$nextMonth = $monthStart->modify('+1 month')->format('Y-m');
$currentMonth = date('Y-m');
$appointmentsByDate = [];
$monthAppointments = [];

foreach ($appointments as $appointment) {
    $appointmentDate = substr($appointment['date_time'], 0, 10);
    $appointmentsByDate[$appointmentDate][] = $appointment;

    if (substr($appointment['date_time'], 0, 7) === $calendarMonth) {
        $monthAppointments[] = $appointment;
    }
}

$defaultDateTime = (new DateTimeImmutable('now'))->modify('+1 hour')->format('Y-m-d\TH:i');
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#10172a">
    <title>Meu Tempo | Compromissos</title>
    <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
    <header class="topbar">
        <a class="brand" href="/" aria-label="Meu Tempo, início">
            <span class="brand-mark" aria-hidden="true">M</span>
            <span>meu tempo<span class="brand-dot">.</span></span>
        </a>
        <span class="topbar-note">Organize o que importa</span>
    </header>

    <main class="page-shell">
        <section class="intro">
            <div>
                <p class="eyebrow">SEU ESPAÇO, SEU TEMPO</p>
                <h1>Meu Tempo</h1>
                <p class="intro-copy">Planeje encontros, registre detalhes e mantenha todo mundo por dentro.</p>
            </div>
        </section>

        <section class="summary" aria-label="Resumo da agenda">
            <article class="summary-card">
                <span class="summary-icon icon-calendar" aria-hidden="true"></span>
                <div>
                    <p class="summary-label">Na agenda</p>
                    <p class="summary-value"><?= count($appointments) ?> <span><?= count($appointments) === 1 ? 'compromisso' : 'compromissos' ?></span></p>
                </div>
            </article>
            <article class="summary-card">
                <span class="summary-icon icon-upcoming" aria-hidden="true"></span>
                <div>
                    <p class="summary-label">A seguir</p>
                    <p class="summary-value"><?= $upcomingCount ?> <span>por acontecer</span></p>
                </div>
            </article>
        </section>

        <?php if (is_array($flash)): ?>
            <div class="notice notice-<?= e((string) $flash['type']) ?>" role="status">
                <span><?= e((string) $flash['message']) ?></span>
                <a class="notice-dismiss" href="/" aria-label="Fechar aviso">&times;</a>
            </div>
        <?php endif; ?>

        <div class="content-grid">
            <section class="appointments-section" aria-labelledby="appointments-title">
                <div class="section-heading">
                    <div>
                        <p class="eyebrow">VISÃO GERAL</p>
                        <h2 id="appointments-title">Seus compromissos</h2>
                    </div>
                    <span class="count-pill"><?= count($monthAppointments) ?></span>
                </div>

                <!-- Os eventos levam aos detalhes abaixo, onde também é possível gerenciá-los. -->
                <div class="calendar-panel">
                    <div class="calendar-toolbar">
                        <a class="calendar-nav" href="/?month=<?= e($previousMonth) ?>" aria-label="Mês anterior">&lsaquo;</a>
                        <h3><?= e($monthNames[(int) $monthStart->format('n') - 1] . ' ' . $monthStart->format('Y')) ?></h3>
                        <a class="calendar-nav" href="/?month=<?= e($nextMonth) ?>" aria-label="Próximo mês">&rsaquo;</a>
                        <?php if ($calendarMonth !== $currentMonth): ?>
                            <a class="calendar-today" href="/?month=<?= e($currentMonth) ?>">Hoje</a>
                        <?php endif; ?>
                    </div>
                    <div class="calendar-scroll">
                        <div class="calendar-weekdays" aria-hidden="true">
                            <?php foreach (['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'] as $weekday): ?>
                                <span><?= e($weekday) ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="calendar-grid">
                            <?php for ($day = $calendarStart; $day <= $calendarEnd; $day = $day->modify('+1 day')): ?>
                                <?php
                                $dayKey = $day->format('Y-m-d');
                                $isOutsideMonth = $day->format('Y-m') !== $calendarMonth;
                                $isToday = $dayKey === date('Y-m-d');
                                ?>
                                <article class="calendar-day<?= $isOutsideMonth ? ' calendar-day-outside' : '' ?><?= $isToday ? ' calendar-day-today' : '' ?>" aria-label="<?= e($day->format('d/m/Y')) ?>">
                                    <time class="calendar-day-number" datetime="<?= e($dayKey) ?>"><?= e($day->format('j')) ?></time>
                                    <?php if (isset($appointmentsByDate[$dayKey])): ?>
                                        <ul class="calendar-events">
                                            <?php foreach ($appointmentsByDate[$dayKey] as $appointment): ?>
                                                <?php $eventMonth = substr($appointment['date_time'], 0, 7); ?>
                                                <li>
                                                    <a class="calendar-event" href="/?month=<?= e($eventMonth) ?>#appointment-<?= e($appointment['id']) ?>" title="<?= e($appointment['title']) ?>">
                                                        <time datetime="<?= e($appointment['date_time']) ?>"><?= e(substr($appointment['date_time'], 11, 5)) ?></time>
                                                        <span><?= e($appointment['title']) ?></span>
                                                    </a>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </article>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <?php if ($monthAppointments === []): ?>
                        <p class="calendar-empty">Não há compromissos neste mês.</p>
                    <?php endif; ?>
                </div>

                <?php if ($monthAppointments !== []): ?>
                    <div class="month-appointments">
                        <h3>Detalhes e gerenciamento</h3>
                        <div class="appointment-list">
                            <?php foreach ($monthAppointments as $appointment): ?>
                                <?php
                                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $appointment['date_time']);
                                $isUpcoming = $appointment['date_time'] >= date('Y-m-d\TH:i');
                                ?>
                                <article class="appointment-card" id="appointment-<?= e($appointment['id']) ?>">
                                    <div class="appointment-date">
                                        <span class="date-month"><?= e($monthAbbreviations[(int) $date->format('n') - 1]) ?></span>
                                        <span class="date-day"><?= e($date->format('d')) ?></span>
                                        <span class="date-weekday"><?= e($weekdayNames[(int) $date->format('w')]) ?></span>
                                    </div>
                                    <div class="appointment-main">
                                        <div class="appointment-heading">
                                            <div>
                                                <div class="appointment-meta">
                                                    <span class="time-label"><?= e($date->format('H:i')) ?></span>
                                                    <span class="meta-separator">·</span>
                                                    <span><?= $isUpcoming ? 'Agendado' : 'Realizado' ?></span>
                                                </div>
                                                <h3><?= e($appointment['title']) ?></h3>
                                            </div>
                                            <form method="post" class="inline-form" onsubmit="return confirm('Excluir este compromisso e todas as pessoas vinculadas?')">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="appointment_id" value="<?= e($appointment['id']) ?>">
                                                <button class="icon-button delete-button" type="submit" aria-label="Excluir compromisso" title="Excluir compromisso">
                                                    <span aria-hidden="true">×</span>
                                                </button>
                                            </form>
                                        </div>
                                        <p class="appointment-description"><?= nl2br(e($appointment['description'])) ?></p>

                                        <div class="people-block">
                                            <div class="people-heading">
                                                <span class="people-label">PESSOAS ENVOLVIDAS</span>
                                                <span class="people-count"><?= count($appointment['people']) ?></span>
                                            </div>
                                            <?php if ($appointment['people'] === []): ?>
                                                <p class="no-people">Ainda não há participantes.</p>
                                            <?php else: ?>
                                                <ul class="people-list">
                                                    <?php foreach ($appointment['people'] as $person): ?>
                                                        <li class="person-chip">
                                                            <span class="person-avatar" aria-hidden="true"><?= e(firstLetter($person['name'])) ?></span>
                                                            <span><?= e($person['name']) ?></span>
                                                            <form method="post" class="inline-form">
                                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                                <input type="hidden" name="action" value="remove_person">
                                                                <input type="hidden" name="appointment_id" value="<?= e($appointment['id']) ?>">
                                                                <input type="hidden" name="person_id" value="<?= e($person['id']) ?>">
                                                                <button class="person-remove" type="submit" aria-label="Remover <?= e($person['name']) ?>" title="Remover pessoa">&times;</button>
                                                            </form>
                                                        </li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            <?php endif; ?>
                                            <form method="post" class="add-person-form">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="add_person">
                                                <input type="hidden" name="appointment_id" value="<?= e($appointment['id']) ?>">
                                                <label class="sr-only" for="person-<?= e($appointment['id']) ?>">Nome da pessoa</label>
                                                <input id="person-<?= e($appointment['id']) ?>" name="person_name" type="text" maxlength="120" placeholder="Adicionar pessoa..." required>
                                                <button type="submit">Adicionar</button>
                                            </form>
                                        </div>

                                        <details class="edit-details">
                                            <summary>Editar compromisso</summary>
                                            <form method="post" class="edit-form">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="update">
                                                <input type="hidden" name="appointment_id" value="<?= e($appointment['id']) ?>">
                                                <label>
                                                    <span>Data e horário</span>
                                                    <input type="datetime-local" name="date_time" value="<?= e($appointment['date_time']) ?>" required>
                                                </label>
                                                <label>
                                                    <span>Título</span>
                                                    <input type="text" name="title" value="<?= e($appointment['title']) ?>" maxlength="160" required>
                                                </label>
                                                <label>
                                                    <span>Descrição</span>
                                                    <textarea name="description" rows="3" maxlength="2000" required><?= e($appointment['description']) ?></textarea>
                                                </label>
                                                <button class="button button-secondary" type="submit">Salvar alterações</button>
                                            </form>
                                        </details>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>

            <aside class="form-panel" id="novo-compromisso">
                <div class="form-panel-heading">
                    <span class="form-icon" aria-hidden="true">+</span>
                    <div>
                        <p class="eyebrow">VAMOS PLANEJAR</p>
                        <h2>Novo compromisso</h2>
                    </div>
                </div>
                <p class="form-intro">Preencha as informações. Você poderá adicionar pessoas depois de salvar.</p>
                <form method="post" class="create-form">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="create">
                    <label>
                        <span>Título do compromisso</span>
                        <input type="text" name="title" maxlength="160" placeholder="Ex.: Reunião de equipe" required>
                    </label>
                    <label>
                        <span>Data e horário</span>
                        <input type="datetime-local" name="date_time" value="<?= e($defaultDateTime) ?>" required>
                    </label>
                    <label>
                        <span>Descrição</span>
                        <textarea name="description" rows="4" maxlength="2000" placeholder="Adicione detalhes importantes..." required></textarea>
                    </label>
                    <button class="button button-primary submit-button" type="submit">Salvar compromisso <span aria-hidden="true">→</span></button>
                </form>
                <div class="privacy-note">
                    <span class="privacy-icon" aria-hidden="true">✓</span>
                    Seus dados ficam salvos no banco MongoDB conectado.
                </div>
            </aside>
        </div>
    </main>
    <footer class="footer">Seu tempo, bem organizado.</footer>
</body>
</html>
