<?php
/**
 * migrate_permissions.php
 *
 * Purpose: migrate existing JSON `usuarios.permissions` + derived roles (nivel, supervisores_departamento)
 * into a relational permissions model (permissions, roles, user_permissions, user_roles, user_department_roles).
 *
 * IMPORTANT: This script will NOT modify anything by default. Run with --execute to perform writes.
 *
 * Usage examples:
 *  php migrate_permissions.php --dry-run
 *  php migrate_permissions.php --execute --apply-schema
 *
 * Steps performed:
 *  - Optionally applies SQL schema from `../sql/permissions_schema_and_seed.sql` if --apply-schema is passed.
 *  - Reads users and their JSON permissions and populates `user_permissions`.
 *  - Maps `nivel=3` to `admin` role and `supervisores_departamento` rows to `supervisor` role (department-scoped).
 *  - By default prints counts and SQL operations; only performs INSERTs when --execute is provided.
 */

$opts = getopt('', ['dry-run','execute','apply-schema','sql-file::','help']);
$dryRun = isset($opts['dry-run']) && !$opts['execute'];
$execute = isset($opts['execute']);
$applySchema = isset($opts['apply-schema']);
$sqlFile = $opts['sql-file'] ?? __DIR__ . '/../sql/permissions_schema_and_seed.sql';

if (isset($opts['help'])) {
    echo "Usage: php migrate_permissions.php [--dry-run] [--execute] [--apply-schema] [--sql-file=path]\n";
    exit(0);
}

require_once __DIR__ . '/cli-bootstrap.php';
$mysqli = intranetDatabase();

function runSqlFile($mysqli, $path) {
    if (!file_exists($path)) {
        echo "SQL file not found: $path\n";
        return false;
    }
    $sql = file_get_contents($path);
    if ($sql === false) return false;
    if ($mysqli->multi_query($sql)) {
        do {
            if ($res = $mysqli->store_result()) {
                $res->free();
            }
        } while ($mysqli->more_results() && $mysqli->next_result());
        return true;
    }
    return false;
}

if ($applySchema) {
    echo "Applying schema from $sqlFile\n";
    if ($dryRun) {
        echo "Dry-run: not executing SQL. Run with --execute --apply-schema to apply.\n";
    } else {
        if (!$execute) {
            echo "To apply schema run with --execute --apply-schema\n";
            exit(1);
        }
        $ok = runSqlFile($mysqli, $sqlFile);
        if (!$ok) {
            echo "Failed applying schema. Aborting.\n";
            exit(1);
        }
        echo "Schema applied.\n";
    }
}

// Helper: get permission id by code cached
$permCache = [];
function getPermissionId($mysqli, $code) {
    global $permCache;
    if (isset($permCache[$code])) return $permCache[$code];
    $stmt = $mysqli->prepare("SELECT id FROM permissions WHERE code = ? LIMIT 1");
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $stmt->bind_result($id);
    if ($stmt->fetch()) {
        $stmt->close();
        $permCache[$code] = $id;
        return $id;
    }
    $stmt->close();
    return null;
}

// Helper: get role id by name
$roleCache = [];
function getRoleId($mysqli, $name) {
    global $roleCache;
    if (isset($roleCache[$name])) return $roleCache[$name];
    $stmt = $mysqli->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->bind_result($id);
    if ($stmt->fetch()) {
        $stmt->close();
        $roleCache[$name] = $id;
        return $id;
    }
    $stmt->close();
    return null;
}

// Prepare inserts counters
$inserted_user_permissions = 0;
$inserted_user_roles = 0;
$inserted_user_dept_roles = 0;

// 1) Migrate JSON permissions
echo "Scanning users with JSON permissions...\n";
$res = $mysqli->query("SELECT id, permissions, nivel FROM usuarios");
if (!$res) { echo "Failed to query usuarios: " . $mysqli->error . "\n"; exit(1); }
while ($row = $res->fetch_assoc()) {
    $uid = (int)$row['id'];
    $nivel = isset($row['nivel']) ? (int)$row['nivel'] : 0;
    $permsJson = $row['permissions'];
    if ($permsJson) {
        $decoded = json_decode($permsJson, true);
        if (!is_array($decoded)) continue;
        foreach ($decoded as $module => $actions) {
            if (!is_array($actions)) continue;
            foreach ($actions as $action => $value) {
                // value may be '1' or array; normalize
                if (is_array($value)) {
                    // if nested like {"access":"1","view":"1"}
                    foreach ($value as $subAct => $v2) {
                        if (!$v2) continue;
                        $code = "$module.$subAct";
                        $pid = getPermissionId($mysqli, $code);
                        if ($pid) {
                            if ($execute) {
                                $stmt = $mysqli->prepare("INSERT IGNORE INTO user_permissions (user_id, permission_id, granted_by) VALUES (?,?,NULL)");
                                $stmt->bind_param('ii',$uid,$pid);
                                $stmt->execute();
                                $stmt->close();
                            }
                            $inserted_user_permissions++;
                        }
                    }
                } else {
                    if (!$value) continue;
                    $code = "$module.$action";
                    $pid = getPermissionId($mysqli, $code);
                    if ($pid) {
                        if ($execute) {
                            $stmt = $mysqli->prepare("INSERT IGNORE INTO user_permissions (user_id, permission_id, granted_by) VALUES (?,?,NULL)");
                            $stmt->bind_param('ii',$uid,$pid);
                            $stmt->execute();
                            $stmt->close();
                        }
                        $inserted_user_permissions++;
                    }
                }
            }
        }
    }
    // nivel -> role mapping (admin)
    if ($nivel === 5) {
        $rId = getRoleId($mysqli, 'admin');
        if ($rId) {
            if ($execute) {
                $stmt = $mysqli->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, assigned_by) VALUES (?,?,NULL)");
                $stmt->bind_param('ii',$uid,$rId);
                $stmt->execute();
                $stmt->close();
            }
            $inserted_user_roles++;
        }
    }
}
$res->free();

// 2) Migrate supervisors (supervisores_departamento)
echo "Scanning supervisors (supervisores_departamento)...\n";
$res2 = $mysqli->query("SELECT supervisor_id, departamento_id FROM supervisores_departamento");
if ($res2) {
    while ($row = $res2->fetch_assoc()) {
        $uid = (int)$row['supervisor_id'];
        $dept = (int)$row['departamento_id'];
        $rId = getRoleId($mysqli, 'supervisor');
        if ($rId) {
            if ($execute) {
                $stmt = $mysqli->prepare("INSERT IGNORE INTO user_department_roles (user_id, role_id, departamento_id) VALUES (?,?,?)");
                $stmt->bind_param('iii',$uid,$rId,$dept);
                $stmt->execute();
                $stmt->close();
                // also ensure user_roles has supervisor role (global)
                $stmt2 = $mysqli->prepare("INSERT IGNORE INTO user_roles (user_id, role_id, assigned_by) VALUES (?,?,NULL)");
                $stmt2->bind_param('ii',$uid,$rId);
                $stmt2->execute();
                $stmt2->close();
            }
            $inserted_user_dept_roles++;
            $inserted_user_roles++;
        }
    }
    $res2->free();
}

// Summary
echo "\nMigration summary (dry-run/execute mode):\n";
echo "User permission assignments discovered: $inserted_user_permissions\n";
echo "User role assignments created: $inserted_user_roles\n";
echo "User department-role assignments: $inserted_user_dept_roles\n";

if ($dryRun) {
    echo "Dry-run: no DB writes performed. To apply changes run with --execute.\n";
} else if ($execute) {
    echo "Execute: inserts attempted (duplicates ignored). Review tables user_permissions/user_roles/user_department_roles.\n";
}

$mysqli->close();
