<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$method = $_SERVER['REQUEST_METHOD'];
$input  = json_decode(file_get_contents('php://input'), true);

$conn = mysqli_connect('127.0.0.1', 'root', '', 'ddp_v5_draft3');
mysqli_set_charset($conn, 'utf8');

// ── Named-query route (?query=<name>) ─────────────────────────────────────────
// All joins and computed fields live here. Each name is explicitly whitelisted
// so there is no risk of arbitrary SQL injection.
$queryName = isset($_GET['query']) ? preg_replace('/[^a-z0-9_]+/i', '', $_GET['query']) : null;

if ($queryName && $method === 'GET') {
    header('Content-Type: application/json');
    handleNamedQuery($conn, $queryName);
    mysqli_close($conn);
    exit();
}

// ── Generic single-table CRUD route (?table=<name>) ──────────────────────────
$allowed_tables = [
    'round_def', 'archer_details', 'division', 'comp',
    'categories', 'age_class', 'staging_table', 'staging_end', 'staging_arrow',
    'equivalent_rounds', 'range_def'
];

$table = preg_replace('/[^a-z0-9_]+/i', '', isset($_GET['table']) ? $_GET['table'] : '');

if (!in_array($table, $allowed_tables)) {
    http_response_code(400);
    echo 'ERROR: Invalid or missing table';
    exit();
}

$fld = preg_replace('/[^a-z0-9_]+/i', '', isset($_GET['fld']) ? $_GET['fld'] : '');
$key = isset($_GET['key']) ? $_GET['key'] : null;

if (isset($input) && is_array($input)) {
    $columns = array_map(fn($col) => preg_replace('/[^a-z0-9_]+/i', '', $col), array_keys($input));
    $values  = array_map(function ($v) use ($conn) {
        return $v === null ? null : mysqli_real_escape_string($conn, (string)$v);
    }, array_values($input));

    $set = '';
    for ($i = 0; $i < count($columns); $i++) {
        $set .= ($i > 0 ? ',' : '') . '`' . $columns[$i] . '`=';
        $set .= ($values[$i] === null ? 'NULL' : '"' . $values[$i] . '"');
    }
}

$where = ($fld && $key !== null)
    ? " WHERE `$fld`='" . mysqli_real_escape_string($conn, $key) . "'"
    : '';

switch ($method) {
    case 'GET':    $sql = "SELECT * FROM `$table`$where"; break;
    case 'PUT':    $sql = "UPDATE `$table` SET $set" . ($where ?: " WHERE 0=1"); break;
    case 'POST':   $sql = "INSERT INTO `$table` SET $set"; break;
    case 'DELETE': $sql = "DELETE FROM `$table`" . ($where ?: " WHERE 0=1"); break;
}

$result = mysqli_query($conn, $sql);
if ($result) {
    if ($method === 'GET') {
        header('Content-Type: application/json');
        echo '[';
        for ($i = 0; $i < mysqli_num_rows($result); $i++) {
            echo ($i > 0 ? ',' : '') . json_encode(mysqli_fetch_object($result));
        }
        echo ']';
    } elseif ($method === 'POST') {
        echo mysqli_insert_id($conn);
    } else {
        echo mysqli_affected_rows($conn);
    }
} else {
    echo 'ERROR: ' . mysqli_error($conn);
}

mysqli_close($conn);

// ── Named query implementations ───────────────────────────────────────────────

function handleNamedQuery($conn, $name) {
    switch ($name) {

        // Everything the setup screen needs — 6 tables, 1 HTTP request.
        // Rounds come pre-joined with their arrow counts from range_def.
        case 'setup_data':
            echo json_encode([
                'rounds'            => queryRows($conn, "
                    SELECT rd.round_def_id,
                           rd.round_name,
                           COALESCE(SUM(rng.num_ends) * 6, 0) AS arrow_count
                    FROM   round_def rd
                    LEFT JOIN range_def rng ON rng.round_def_id = rd.round_def_id
                    GROUP  BY rd.round_def_id, rd.round_name
                    ORDER  BY rd.round_name
                "),
                'archers'           => queryRows($conn,
                    "SELECT * FROM archer_details ORDER BY name_surname, name_given"
                ),
                'divisions'         => queryRows($conn,
                    "SELECT * FROM division ORDER BY division_name"
                ),
                'age_classes'       => queryRows($conn,
                    "SELECT * FROM age_class ORDER BY gender, min_age"
                ),
                'categories'        => queryRows($conn,
                    "SELECT * FROM categories"
                ),
                'equivalent_rounds' => queryRows($conn,
                    "SELECT * FROM equivalent_rounds"
                ),
            ]);
            break;

        // Valid age classes for one archer on one round.
        // Params: round_id (int), gender (M/F), age (int)
        // Applies the same three-case equivalency logic as the old JS.
        case 'valid_age_classes':
            $round_id = (int)($_GET['round_id'] ?? 0);
            $gender   = mysqli_real_escape_string($conn, $_GET['gender'] ?? '');
            $age      = (int)($_GET['age'] ?? 0);

            if (!$round_id || !$gender || !$age) {
                http_response_code(400);
                echo json_encode(['error' => 'Missing round_id, gender, or age']);
                return;
            }

            $caseA = (int)queryScalar($conn,
                "SELECT COUNT(*) FROM equivalent_rounds WHERE equivalent_round_id = $round_id"
            ) > 0;

            if ($caseA) {
                // Round is an equivalent — only listed categories are valid
                $sql = "
                    SELECT DISTINCT ac.*
                    FROM   age_class ac
                    JOIN   categories c ON c.age_class_id = ac.age_class_id
                    WHERE  c.category_id IN (
                               SELECT category_id FROM equivalent_rounds
                               WHERE  equivalent_round_id = $round_id
                           )
                    AND    ac.gender = '$gender'
                    AND    (ac.min_age IS NULL OR ac.min_age <= $age)
                    AND    (ac.max_age IS NULL OR ac.max_age >= $age)
                ";
            } else {
                $caseB = (int)queryScalar($conn,
                    "SELECT COUNT(*) FROM equivalent_rounds WHERE base_round_id = $round_id"
                ) > 0;

                if ($caseB) {
                    // Round is the base — categories NOT in the table shoot it directly
                    $sql = "
                        SELECT DISTINCT ac.*
                        FROM   age_class ac
                        JOIN   categories c ON c.age_class_id = ac.age_class_id
                        WHERE  c.category_id NOT IN (SELECT category_id FROM equivalent_rounds)
                        AND    ac.gender = '$gender'
                        AND    (ac.min_age IS NULL OR ac.min_age <= $age)
                        AND    (ac.max_age IS NULL OR ac.max_age >= $age)
                    ";
                } else {
                    // Round not in table at all — no round restriction
                    $sql = "
                        SELECT * FROM age_class
                        WHERE  gender = '$gender'
                        AND    (min_age IS NULL OR min_age <= $age)
                        AND    (max_age IS NULL OR max_age >= $age)
                    ";
                }
            }
            echo json_encode(queryRows($conn, $sql));
            break;

        // Valid divisions for one archer (by age class) on one round.
        // Params: round_id (int), age_class_id (int)
        case 'valid_divisions':
            $round_id     = (int)($_GET['round_id']     ?? 0);
            $age_class_id = (int)($_GET['age_class_id'] ?? 0);

            if (!$round_id || !$age_class_id) {
                echo json_encode(queryRows($conn, "SELECT * FROM division ORDER BY division_name"));
                return;
            }

            $caseA = (int)queryScalar($conn,
                "SELECT COUNT(*) FROM equivalent_rounds WHERE equivalent_round_id = $round_id"
            ) > 0;

            if ($caseA) {
                $sql = "
                    SELECT DISTINCT d.*
                    FROM   division d
                    JOIN   categories c ON c.division_id = d.division_id
                    WHERE  c.category_id IN (
                               SELECT category_id FROM equivalent_rounds
                               WHERE  equivalent_round_id = $round_id
                           )
                    AND    c.age_class_id = $age_class_id
                    ORDER  BY d.division_name
                ";
            } else {
                $caseB = (int)queryScalar($conn,
                    "SELECT COUNT(*) FROM equivalent_rounds WHERE base_round_id = $round_id"
                ) > 0;

                if ($caseB) {
                    $sql = "
                        SELECT DISTINCT d.*
                        FROM   division d
                        JOIN   categories c ON c.division_id = d.division_id
                        WHERE  c.category_id NOT IN (SELECT category_id FROM equivalent_rounds)
                        AND    c.age_class_id = $age_class_id
                        ORDER  BY d.division_name
                    ";
                } else {
                    $sql = "SELECT * FROM division ORDER BY division_name";
                }
            }
            echo json_encode(queryRows($conn, $sql));
            break;

        default:
            http_response_code(400);
            echo json_encode(['error' => "Unknown query: $name"]);
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function queryRows($conn, $sql) {
    $result = mysqli_query($conn, $sql);
    if (!$result) {
        return ['__error' => mysqli_error($conn)];
    }
    $rows = [];
    while ($row = mysqli_fetch_object($result)) {
        $rows[] = $row;
    }
    return $rows;
}

function queryScalar($conn, $sql) {
    $result = mysqli_query($conn, $sql);
    if (!$result) return 0;
    $row = mysqli_fetch_row($result);
    return $row[0] ?? 0;
}
?>
