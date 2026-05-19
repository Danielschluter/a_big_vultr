<?php
require 'db.php';

$message = '';
$messageType = '';
$uploaded_file = null;
$preview = false;
$preview_headers = [];
$preview_clean_headers = [];
$preview_rows = [];
$inferred_types = [];
$selected_types = [];
$preview_file = '';
$original_filename = '';
$table_name = '';

$valid_column_types = [
    'TEXT' => 'TEXT',
    'VARCHAR(255)' => 'VARCHAR(255)',
    'VARCHAR(100)' => 'VARCHAR(100)',
    'INTEGER' => 'INTEGER',
    'BIGINT' => 'BIGINT',
    'NUMERIC' => 'NUMERIC',
    'DECIMAL(15,2)' => 'DECIMAL(15,2)',
    'REAL' => 'REAL',
    'DATE' => 'DATE',
    'TIMESTAMP' => 'TIMESTAMP',
    'BOOLEAN' => 'BOOLEAN',
];

function sanitize_table_name($name) {
    return preg_replace('/[^a-zA-Z0-9_]/', '', trim($name));
}

function sanitize_column_names(array $headers) {
    $cleaned = [];
    $counts = [];

    foreach ($headers as $header) {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '_', trim($header));
        if ($name === '') {
            $name = 'column';
        }

        if (isset($counts[$name])) {
            $counts[$name]++;
            $name .= '_' . $counts[$name];
        } else {
            $counts[$name] = 0;
        }

        $cleaned[] = $name;
    }

    return $cleaned;
}

function parse_csv_file(string $path): array {
    if (!is_readable($path)) {
        throw new Exception('Unable to read uploaded CSV file.');
    }

    $headers = [];
    $rows = [];
    if (($handle = fopen($path, 'r')) !== false) {
        $rowIndex = 0;
        while (($data = fgetcsv($handle, 0, ',')) !== false) {
            if ($rowIndex === 0) {
                if (isset($data[0])) {
                    $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]);
                }
                $headers = $data;
            } else {
                $rows[] = $data;
            }
            $rowIndex++;
        }
        fclose($handle);
    }

    return [$headers, $rows];
}

function infer_column_type(array $rows, int $index): string {
    $all_numeric = true;
    $all_integer = true;
    $all_boolean = true;

    $sample_rows = array_slice($rows, 0, min(10, count($rows)));

    foreach ($sample_rows as $row) {
        $value = trim($row[$index] ?? '');
        if ($value === '') {
            continue;
        }

        $lower = strtolower($value);
        $is_boolean = in_array($lower, ['0', '1', 'true', 'false', 'yes', 'no'], true);
        if (!$is_boolean) {
            $all_boolean = false;
        }

        if (!is_numeric($value)) {
            $all_numeric = false;
            $all_integer = false;
        } elseif (strpos($value, '.') !== false) {
            $all_integer = false;
        }
    }

    if ($all_boolean && !$all_numeric) {
        return 'BOOLEAN';
    }

    if ($all_numeric) {
        return $all_integer ? 'INTEGER' : 'NUMERIC';
    }

    return 'TEXT';
}

function is_valid_preview_file(string $path): bool {
    $realPath = realpath($path);
    if ($realPath === false) {
        return false;
    }

    $tempDir = realpath(sys_get_temp_dir());
    if ($tempDir === false) {
        return false;
    }

    return str_starts_with($realPath, $tempDir . DIRECTORY_SEPARATOR) && str_contains(basename($realPath), 'csv_import_');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $table_name = sanitize_table_name($_POST['table_name'] ?? '');
    if ($table_name === '') {
        $table_name = 'imported_data';
    }

    $action = $_POST['action'] ?? 'preview';

    if ($action === 'insert' && !empty($_POST['preview_file'])) {
        try {
            $preview_file = $_POST['preview_file'];
            if (!is_valid_preview_file($preview_file)) {
                throw new Exception('Invalid temporary CSV file. Please upload again.');
            }

            [$headers, $rows] = parse_csv_file($preview_file);
            if (empty($headers)) {
                throw new Exception('CSV file is empty');
            }
            if (empty($rows)) {
                throw new Exception('CSV file has no data rows');
            }

            $clean_headers = sanitize_column_names($headers);
            $selected_types = [];
            foreach ($clean_headers as $header) {
                $type = $_POST['column_types'][$header] ?? 'TEXT';
                $selected_types[$header] = array_key_exists($type, $valid_column_types) ? $type : 'TEXT';
            }

            $pdo = get_db();
            $table_exists_query = "SELECT EXISTS (SELECT FROM information_schema.tables WHERE table_name = ?)";
            $stmt = $pdo->prepare($table_exists_query);
            $stmt->execute([$table_name]);
            $table_exists = $stmt->fetchColumn();

            if (!$table_exists) {
                $create_sql = "CREATE TABLE $table_name (id SERIAL PRIMARY KEY";
                foreach ($clean_headers as $header) {
                    $create_sql .= ", \"$header\" " . $selected_types[$header];
                }
                $create_sql .= ")";
                $pdo->exec($create_sql);
                $message = "Table '$table_name' created successfully. ";
            } else {
                $message = "Inserting data into existing table '$table_name'. ";
            }

            $insert_sql = "INSERT INTO $table_name (" . implode(', ', array_map(fn($h) => "\"$h\"", $clean_headers)) . ") VALUES (" . implode(', ', array_fill(0, count($clean_headers), '?')) . ")";
            $stmt = $pdo->prepare($insert_sql);
            $inserted = 0;

            foreach ($rows as $row) {
                $values = [];
                foreach ($clean_headers as $idx => $header) {
                    $value = trim($row[$idx] ?? '');
                    $values[] = $value === '' ? null : $value;
                }
                $stmt->execute($values);
                $inserted++;
            }

            $message .= "Successfully inserted $inserted rows into '$table_name'.";
            $messageType = 'success';
            $uploaded_file = [
                'name' => htmlspecialchars($_POST['original_filename'] ?? 'CSV file'),
                'table' => htmlspecialchars($table_name),
                'rows' => $inserted,
                'headers' => $clean_headers,
            ];
            unlink($preview_file);
            $preview = false;
        } catch (Exception $e) {
            $message = 'Error: ' . htmlspecialchars($e->getMessage());
            $messageType = 'error';

            if (!empty($preview_file) && is_valid_preview_file($preview_file)) {
                [$preview_headers, $preview_rows] = parse_csv_file($preview_file);
                $preview_clean_headers = sanitize_column_names($preview_headers);
                $preview = true;
            }
        }
    } elseif ($action === 'preview' && isset($_FILES['csv_file'])) {
        $file = $_FILES['csv_file'];
        $original_filename = $file['name'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $message = 'File upload error: ' . $file['error'];
            $messageType = 'error';
        } elseif ($file['type'] !== 'text/csv' && pathinfo($file['name'], PATHINFO_EXTENSION) !== 'csv') {
            $message = 'Please upload a valid CSV file';
            $messageType = 'error';
        } else {
            try {
                [$headers, $rows] = parse_csv_file($file['tmp_name']);
                if (empty($headers)) {
                    throw new Exception('CSV file is empty');
                }
                if (empty($rows)) {
                    throw new Exception('CSV file has no data rows');
                }

                $preview_headers = $headers;
                $preview_rows = array_slice($rows, 0, 5);
                $preview_clean_headers = sanitize_column_names($headers);
                foreach ($preview_clean_headers as $idx => $header) {
                    $inferred_types[$header] = infer_column_type($rows, $idx);
                }
                $selected_types = $inferred_types;

                $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'csv_import_' . bin2hex(random_bytes(16)) . '.csv';
                if (!move_uploaded_file($file['tmp_name'], $tempPath)) {
                    if (!copy($file['tmp_name'], $tempPath)) {
                        throw new Exception('Unable to preserve uploaded CSV file for preview.');
                    }
                }

                $preview = true;
                $preview_file = $tempPath;
            } catch (Exception $e) {
                $message = 'Error: ' . htmlspecialchars($e->getMessage());
                $messageType = 'error';
            }
        }
    }
}

// Fetch existing tables
$existing_tables = [];
try {
    $pdo = get_db();
    $stmt = $pdo->query("
        SELECT table_name FROM information_schema.tables 
        WHERE table_schema = 'public' 
        ORDER BY table_name
    ");
    $existing_tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    // Silently fail
}
?>
<!doctype html>
<html>
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CSV Import</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            /*background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);*/
            background: #f0f2ff;
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
            overflow: hidden;
        }
        header {
            background: linear-gradient(135deg, #57789e 0%, #415A77 100%);
            color: white;
            padding: 30px;
            text-align: center;
        }
        header h1 {
            font-size: 28px;
            margin-bottom: 5px;
        }
        header p {
            opacity: 0.9;
            font-size: 14px;
        }
        .content {
            display: grid;
            grid-template-columns: 250px 1fr;
            min-height: 600px;
        }
        .alert {
            padding: 15px 20px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-size: 14px;
        }
        .alert.success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .alert.error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .form-group {
            margin-bottom: 20px;
        }
        label {
            display: block;
            margin-bottom: 8px;
            font-weight: 500;
            color: #333;
        }
        input[type="file"],
        input[type="text"],
        select {
            width: 100%;
            padding: 10px 12px;
            border: 2px solid #e0e0e0;
            border-radius: 6px;
            font-size: 14px;
            font-family: inherit;
            transition: border-color 0.3s;
        }
        input[type="file"]:focus,
        input[type="text"]:focus,
        select:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }
        .file-label {
            display: block;
            padding: 30px;
            border: 2px dashed #667eea;
            border-radius: 6px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
            background: #f8f9ff;
        }
        .file-label:hover {
            background: #f0f2ff;
            border-color: #764ba2;
        }
        .file-label input[type="file"] {
            display: none;
        }
        .file-name {
            font-size: 14px;
            color: #667eea;
            margin-top: 8px;
        }
        button {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 12px 30px;
            border: none;
            border-radius: 6px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
            width: 100%;
        }
        button:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 20px rgba(102, 126, 234, 0.4);
        }
        button:active {
            transform: translateY(0);
        }
        .result {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 6px;
            margin-top: 20px;
        }
        .result h3 {
            color: #333;
            margin-bottom: 10px;
        }
        .result p {
            color: #666;
            font-size: 14px;
            margin-bottom: 5px;
        }
        .result table {
            width: 100%;
            margin-top: 15px;
            border-collapse: collapse;
            font-size: 13px;
        }
        .result table th,
        .result table td {
            padding: 8px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }
        .result table th {
            background: #e9ecef;
            font-weight: 600;
            color: #333;
        }
        .preview-section {
            background: #f4f6ff;
            border: 1px solid #d7d9f8;
            border-radius: 8px;
            padding: 20px;
            margin-top: 20px;
        }
        .preview-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
            font-size: 13px;
        }
        .preview-table th,
        .preview-table td {
            padding: 10px;
            border: 1px solid #e2e5f0;
            text-align: left;
        }
        .preview-table th {
            background: #eef1ff;
            color: #333;
        }
        .column-type-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
        }
        .column-type-item select {
            width: 100%;
        }
        .preview-note {
            color: #555;
            font-size: 13px;
            margin-top: 10px;
        }
        .tables-section {
            margin-top: 30px;
            padding-top: 30px;
            border-top: 2px solid #e0e0e0;
        }
        .tables-section h3 {
            color: #333;
            margin-bottom: 15px;
            font-size: 16px;
        }
        .table-list {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 10px;
        }
        .table-item {
            background: #f0f2ff;
            padding: 10px 15px;
            border-radius: 4px;
            font-size: 13px;
            color: #667eea;
            font-weight: 500;
            border: 1px solid #d4d9f5;
        }
        .empty-state {
            text-align: center;
            color: #999;
            font-size: 14px;
            padding: 20px;
        }
    </style>
    <script>
        function handleFileSelect(input) {
            const fileName = input.files[0]?.name || 'No file selected';
            const label = input.parentElement.querySelector('.file-name');
            if (label) {
                label.textContent = fileName;
            }
        }
    </script>
  </head>
  <body>
    <div class="container">
      <header>
        <h1>📊 CSV Database Importer</h1>
        <p>Upload a CSV file and automatically create/populate database tables</p>
      </header>
      
      <div class="content">
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>">
                <?php echo $message; ?>
            </div>
        <?php endif; ?>
        
        <form method="POST" enctype="multipart/form-data">
          <input type="hidden" name="action" value="preview">
          <div class="form-group">
            <label>Table Name (optional)</label>
            <input type="text" name="table_name" placeholder="Leave blank for 'imported_data'" value="<?php echo htmlspecialchars($table_name); ?>">
          </div>
          
          <div class="form-group">
            <label>CSV File</label>
            <label class="file-label">
              <input type="file" name="csv_file" accept=".csv" onchange="handleFileSelect(this)" required>
              <div style="font-size: 14px; color: #667eea; font-weight: 500;">
                📁 Click to select CSV file or drag & drop
              </div>
              <div class="file-name"></div>
            </label>
          </div>
          
          <button type="submit">Upload & Preview</button>
        </form>
        
        <?php if ($preview): ?>
            <div class="preview-section">
              <h3>🔎 CSV Preview</h3>
              <p class="preview-note">Review the first rows and select the SQL column types before importing.</p>
              <form method="POST">
                <input type="hidden" name="action" value="insert">
                <input type="hidden" name="preview_file" value="<?php echo htmlspecialchars($preview_file); ?>">
                <input type="hidden" name="table_name" value="<?php echo htmlspecialchars($table_name); ?>">
                <input type="hidden" name="original_filename" value="<?php echo htmlspecialchars($original_filename); ?>">

                <div class="form-group">
                  <label>Choose Column Types</label>
                  <div class="column-type-grid">
                    <?php foreach ($preview_clean_headers as $idx => $header): ?>
                      <div class="column-type-item">
                        <label><?php echo htmlspecialchars($preview_headers[$idx] ?? $header); ?></label>
                        <select name="column_types[<?php echo htmlspecialchars($header); ?>]">
                          <?php foreach ($valid_column_types as $type_key => $type_label): ?>
                            <?php $selectedType = $selected_types[$header] ?? $inferred_types[$header] ?? 'TEXT'; ?>
                            <option value="<?php echo htmlspecialchars($type_key); ?>" <?php echo $selectedType === $type_key ? 'selected' : ''; ?>><?php echo htmlspecialchars($type_label); ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>

                <?php if (!empty($preview_rows)): ?>
                  <div class="form-group">
                    <label>Preview Rows</label>
                    <table class="preview-table">
                      <thead>
                        <tr>
                          <?php foreach ($preview_headers as $header): ?>
                            <th><?php echo htmlspecialchars($header); ?></th>
                          <?php endforeach; ?>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($preview_rows as $row): ?>
                          <tr>
                            <?php foreach ($row as $cell): ?>
                              <td><?php echo htmlspecialchars($cell); ?></td>
                            <?php endforeach; ?>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php endif; ?>

                <button type="submit">Create Table & Import Rows</button>
              </form>
            </div>
        <?php endif; ?>
        
        <?php if ($uploaded_file): ?>
            <div class="result">
              <h3>✅ Import Successful</h3>
              <p><strong>File:</strong> <?php echo $uploaded_file['name']; ?></p>
              <p><strong>Table:</strong> <?php echo $uploaded_file['table']; ?></p>
              <p><strong>Rows Inserted:</strong> <?php echo $uploaded_file['rows']; ?></p>
              <p><strong>Columns:</strong></p>
              <table>
                <thead>
                  <tr>
                    <th>Column Name</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($uploaded_file['headers'] as $header): ?>
                    <tr>
                      <td><?php echo htmlspecialchars($header); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
        <?php endif; ?>
        
        <?php if (!empty($existing_tables)): ?>
            <div class="tables-section">
              <h3>📋 Existing Tables</h3>
              <div class="table-list">
                <?php foreach ($existing_tables as $table): ?>
                    <div class="table-item"><?php echo htmlspecialchars($table); ?></div>
                <?php endforeach; ?>
              </div>
            </div>
        <?php else: ?>
            <div class="tables-section">
              <div class="empty-state">No tables created yet. Upload a CSV to get started!</div>
            </div>
        <?php endif; ?>
      </div>
    </div>
  </body>
</html>
