<?php

declare(strict_types=1);

function private_storage_is_database(): bool
{
    return defined('APP_PRIVATE_STORAGE_DRIVER') && APP_PRIVATE_STORAGE_DRIVER === 'mysql';
}

function private_storage_resolve_file(string $directory, string $fileName)
{
    $path = $directory . DIRECTORY_SEPARATOR . $fileName;
    if (private_storage_is_database()) {
        return is_file($path) && !is_link($path) ? $path : false;
    }

    $resolvedDirectory = realpath($directory);
    $resolvedFile = realpath($path);
    if (
        $resolvedDirectory === false
        || $resolvedFile === false
        || strpos(strtolower($resolvedFile), strtolower($resolvedDirectory . DIRECTORY_SEPARATOR)) !== 0
        || !is_file($resolvedFile)
    ) {
        return false;
    }

    return $resolvedFile;
}

function private_storage_save_uploaded_file(string $temporaryPath, string $targetPath): bool
{
    if (!private_storage_is_database()) {
        return move_uploaded_file($temporaryPath, $targetPath);
    }

    $contents = file_get_contents($temporaryPath);
    if ($contents === false) {
        return false;
    }

    $handle = fopen($targetPath, 'xb');
    if ($handle === false) {
        return false;
    }

    $written = fwrite($handle, $contents);
    $closed = fclose($handle);

    return $written === strlen($contents) && $closed;
}

class DatabasePrivateStorageStream
{
    public $context;
    private $path = '';
    private $buffer = '';
    private $position = 0;
    private $readable = false;
    private $writable = false;
    private $dirty = false;
    private $directoryEntries = [];
    private $directoryPosition = 0;

    private static function relativePath(string $url)
    {
        $prefix = 'dbfs://private';
        if (stripos($url, $prefix) !== 0) {
            return false;
        }

        $remainder = substr($url, strlen($prefix));
        if ($remainder !== '' && $remainder[0] !== '/' && $remainder[0] !== '\\') {
            return false;
        }
        $remainder = str_replace('\\', '/', $remainder);
        $segments = array_values(array_filter(explode('/', trim($remainder, '/')), 'strlen'));
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..' || strpos($segment, "\0") !== false) {
                return false;
            }
        }

        $path = implode('/', $segments);
        if (strlen($path) > 512) {
            return false;
        }

        return $path;
    }

    private static function rowExists(string $table, string $path): bool
    {
        if ($path === '') {
            return true;
        }

        $pdo = get_db();
        $stmt = $pdo->prepare('SELECT 1 FROM ' . $table . ' WHERE path = ? LIMIT 1');
        $stmt->execute([$path]);

        return (bool) $stmt->fetchColumn();
    }

    private static function childPathPattern(string $prefix): string
    {
        return strtr($prefix, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
    }

    private static function statForPath(string $path)
    {
        if ($path === '' || self::rowExists('app_private_directories', $path)) {
            return self::makeStat(0040700, 0, time());
        }

        $pdo = get_db();
        $stmt = $pdo->prepare(
            'SELECT OCTET_LENGTH(content), UNIX_TIMESTAMP(updated_at)
             FROM app_private_files WHERE path = ? LIMIT 1'
        );
        $stmt->execute([$path]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        if (!$row) {
            return false;
        }

        return self::makeStat(0100600, (int) $row[0], (int) $row[1]);
    }

    private static function makeStat(int $mode, int $size, int $modifiedAt): array
    {
        $values = [
            0 => 0,
            1 => 0,
            2 => $mode,
            3 => 1,
            4 => 0,
            5 => 0,
            6 => 0,
            7 => $size,
            8 => $modifiedAt,
            9 => $modifiedAt,
            10 => $modifiedAt,
            11 => -1,
            12 => -1,
            'dev' => 0,
            'ino' => 0,
            'mode' => $mode,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => $size,
            'atime' => $modifiedAt,
            'mtime' => $modifiedAt,
            'ctime' => $modifiedAt,
            'blksize' => -1,
            'blocks' => -1,
        ];

        return $values;
    }

    public function url_stat($url, $flags)
    {
        $path = self::relativePath((string) $url);
        return $path === false ? false : self::statForPath($path);
    }

    public function stream_open($url, $mode, $options, &$openedPath): bool
    {
        $path = self::relativePath((string) $url);
        if ($path === false || $path === '') {
            return false;
        }

        $mode = str_replace('b', '', (string) $mode);
        if (!preg_match('/^([rwaxc])(\+)?$/D', $mode, $matches)) {
            return false;
        }
        $operation = $matches[1];
        $this->readable = $operation === 'r' || isset($matches[2]);
        $this->writable = $operation !== 'r' || isset($matches[2]);
        $parent = dirname(str_replace('/', DIRECTORY_SEPARATOR, $path));
        $parent = str_replace(DIRECTORY_SEPARATOR, '/', $parent);
        $pdo = get_db();

        if ($operation === 'r') {
            $stmt = $parent === '.'
                ? $pdo->prepare('SELECT content FROM app_private_files WHERE path = ? LIMIT 1')
                : $pdo->prepare(
                    'SELECT f.content FROM app_private_files f
                     INNER JOIN app_private_directories d ON d.path = ?
                     WHERE f.path = ? LIMIT 1'
                );
            $stmt->execute($parent === '.' ? [$path] : [$parent, $path]);
            $contents = $stmt->fetchColumn();
            if ($contents === false) {
                return false;
            }

            $this->buffer = (string) $contents;
            $exists = true;
        } else {
            $exists = self::rowExists('app_private_files', $path);
            if ($operation === 'x' && $exists) {
                return false;
            }
            if ($parent !== '.' && !self::rowExists('app_private_directories', $parent)) {
                return false;
            }

            if ($operation === 'x') {
                $reserve = $pdo->prepare('INSERT IGNORE INTO app_private_files (path, content) VALUES (?, ?)');
                $reserve->execute([$path, '']);
                if ($reserve->rowCount() !== 1) {
                    return false;
                }
            }

            if ($exists && $operation !== 'w' && $operation !== 'x') {
                $stmt = $pdo->prepare('SELECT content FROM app_private_files WHERE path = ? LIMIT 1');
                $stmt->execute([$path]);
                $contents = $stmt->fetchColumn();
                $this->buffer = $contents === false ? '' : (string) $contents;
            } else {
                $this->buffer = '';
            }
        }

        $this->path = $path;
        $this->dirty = $operation === 'w' || !$exists;
        $this->position = $operation === 'a' ? strlen($this->buffer) : 0;
        $openedPath = (string) $url;

        return true;
    }

    public function stream_read($count)
    {
        if (!$this->readable || $count < 0) {
            return false;
        }
        $chunk = substr($this->buffer, $this->position, (int) $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_write($data)
    {
        if (!$this->writable) {
            return false;
        }
        $data = (string) $data;
        $length = strlen($data);
        if ($this->position > strlen($this->buffer)) {
            $this->buffer .= str_repeat("\0", $this->position - strlen($this->buffer));
        }
        $this->buffer = substr_replace($this->buffer, $data, $this->position, $length);
        $this->position += $length;
        $this->dirty = true;

        return $length;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->buffer);
    }

    public function stream_seek($offset, $whence = SEEK_SET): bool
    {
        if ($whence === SEEK_SET) {
            $position = (int) $offset;
        } elseif ($whence === SEEK_CUR) {
            $position = $this->position + (int) $offset;
        } elseif ($whence === SEEK_END) {
            $position = strlen($this->buffer) + (int) $offset;
        } else {
            return false;
        }
        if ($position < 0) {
            return false;
        }

        $this->position = $position;
        return true;
    }

    public function stream_truncate($newSize): bool
    {
        if (!$this->writable || $newSize < 0) {
            return false;
        }
        $this->buffer = substr($this->buffer, 0, (int) $newSize);
        if (strlen($this->buffer) < $newSize) {
            $this->buffer .= str_repeat("\0", (int) $newSize - strlen($this->buffer));
        }
        $this->dirty = true;

        return true;
    }

    public function stream_flush(): bool
    {
        if (!$this->dirty) {
            return true;
        }

        $stmt = get_db()->prepare(
            'INSERT INTO app_private_files (path, content) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->bindValue(1, $this->path, PDO::PARAM_STR);
        $stmt->bindValue(2, $this->buffer, PDO::PARAM_LOB);
        $stmt->execute();
        $this->dirty = false;

        return true;
    }

    public function stream_close(): void
    {
        $this->stream_flush();
    }

    public function stream_stat()
    {
        return self::statForPath($this->path);
    }

    public function stream_metadata($url, $option, $value): bool
    {
        return self::relativePath((string) $url) !== false;
    }

    public function stream_lock($operation): bool
    {
        return false;
    }

    public function mkdir($url, $mode, $options): bool
    {
        $path = self::relativePath((string) $url);
        if ($path === false || $path === '') {
            return false;
        }

        $segments = explode('/', $path);
        $current = '';
        foreach ($segments as $index => $segment) {
            $current = $current === '' ? $segment : $current . '/' . $segment;
            $exists = self::rowExists('app_private_directories', $current);
            if ($exists) {
                if ($index === count($segments) - 1 && !($options & STREAM_MKDIR_RECURSIVE)) {
                    return false;
                }
                continue;
            }

            if ($index !== count($segments) - 1 && !($options & STREAM_MKDIR_RECURSIVE)) {
                return false;
            }
            if ($index > 0) {
                $parent = implode('/', array_slice($segments, 0, $index));
                if (!self::rowExists('app_private_directories', $parent)) {
                    return false;
                }
            }
            $stmt = get_db()->prepare('INSERT INTO app_private_directories (path) VALUES (?)');
            $stmt->execute([$current]);
        }

        return true;
    }

    public function rmdir($url, $options): bool
    {
        $path = self::relativePath((string) $url);
        if ($path === false || $path === '' || !self::rowExists('app_private_directories', $path)) {
            return false;
        }
        $prefix = self::childPathPattern($path . '/');
        $pdo = get_db();
        $files = $pdo->prepare('SELECT 1 FROM app_private_files WHERE path LIKE ? LIMIT 1');
        $files->execute([$prefix]);
        if ($files->fetchColumn()) {
            return false;
        }
        $directories = $pdo->prepare('SELECT 1 FROM app_private_directories WHERE path LIKE ? LIMIT 1');
        $directories->execute([$prefix]);
        if ($directories->fetchColumn()) {
            return false;
        }

        $delete = $pdo->prepare('DELETE FROM app_private_directories WHERE path = ?');
        $delete->execute([$path]);

        return $delete->rowCount() === 1;
    }

    public function unlink($url): bool
    {
        $path = self::relativePath((string) $url);
        if ($path === false || $path === '') {
            return false;
        }
        $delete = get_db()->prepare('DELETE FROM app_private_files WHERE path = ?');
        $delete->execute([$path]);

        return $delete->rowCount() === 1;
    }

    public function rename($fromUrl, $toUrl): bool
    {
        $from = self::relativePath((string) $fromUrl);
        $to = self::relativePath((string) $toUrl);
        if ($from === false || $to === false || $from === '' || $to === '' || !self::rowExists('app_private_files', $from)) {
            return false;
        }

        $pdo = get_db();
        $read = $pdo->prepare('SELECT content FROM app_private_files WHERE path = ? LIMIT 1');
        $read->execute([$from]);
        $contents = $read->fetchColumn();
        if ($contents === false) {
            return false;
        }
        $write = $pdo->prepare(
            'INSERT INTO app_private_files (path, content) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_at = CURRENT_TIMESTAMP'
        );
        $write->execute([$to, $contents]);
        $delete = $pdo->prepare('DELETE FROM app_private_files WHERE path = ?');
        $delete->execute([$from]);

        return $delete->rowCount() === 1;
    }

    public function dir_opendir($url, $options): bool
    {
        $path = self::relativePath((string) $url);
        if ($path === false || ($path !== '' && !self::rowExists('app_private_directories', $path))) {
            return false;
        }

        $prefix = $path === '' ? '' : $path . '/';
        $pdo = get_db();
        $directories = $pdo->prepare('SELECT path FROM app_private_directories WHERE path LIKE ?');
        $directories->execute([self::childPathPattern($prefix)]);
        $files = $pdo->prepare('SELECT path FROM app_private_files WHERE path LIKE ?');
        $files->execute([self::childPathPattern($prefix)]);
        $entries = [];
        foreach (array_merge($directories->fetchAll(PDO::FETCH_COLUMN), $files->fetchAll(PDO::FETCH_COLUMN)) as $childPath) {
            $childPath = substr((string) $childPath, strlen($prefix));
            if ($childPath !== '' && strpos($childPath, '/') === false) {
                $entries[$childPath] = true;
            }
        }
        $this->directoryEntries = array_keys($entries);
        sort($this->directoryEntries, SORT_STRING);
        $this->directoryPosition = 0;

        return true;
    }

    public function dir_readdir()
    {
        if (!isset($this->directoryEntries[$this->directoryPosition])) {
            return false;
        }

        return $this->directoryEntries[$this->directoryPosition++];
    }

    public function dir_rewinddir(): bool
    {
        $this->directoryPosition = 0;
        return true;
    }

    public function dir_closedir(): bool
    {
        $this->directoryEntries = [];
        $this->directoryPosition = 0;
        return true;
    }
}

class DatabaseSessionHandler implements SessionHandlerInterface
{
    private $locks = [];

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        $pdo = get_db();
        foreach ($this->locks as $lockName) {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
        $this->locks = [];

        return true;
    }

    public function read(string $id): string
    {
        $pdo = get_db();
        $lockName = 'dc-session-' . substr(hash('sha256', $id), 0, 48);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Unable to lock the application session.');
        }
        $this->locks[$id] = $lockName;

        $stmt = $pdo->prepare('SELECT session_data, expires_at FROM app_sessions WHERE session_id = ? LIMIT 1');
        $stmt->execute([$id]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$session || (int) $session['expires_at'] < time()) {
            return '';
        }

        return (string) $session['session_data'];
    }

    public function write(string $id, string $data): bool
    {
        $expiresAt = time() + (int) ini_get('session.gc_maxlifetime');
        $stmt = get_db()->prepare(
            'INSERT INTO app_sessions (session_id, session_data, expires_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE session_data = VALUES(session_data), expires_at = VALUES(expires_at)'
        );
        $stmt->bindValue(1, $id, PDO::PARAM_STR);
        $stmt->bindValue(2, $data, PDO::PARAM_LOB);
        $stmt->bindValue(3, $expiresAt, PDO::PARAM_INT);

        return $stmt->execute();
    }

    public function destroy(string $id): bool
    {
        $stmt = get_db()->prepare('DELETE FROM app_sessions WHERE session_id = ?');
        $stmt->execute([$id]);

        return true;
    }

    public function gc(int $maxLifetime): int|false
    {
        $pdo = get_db();
        $expiredBefore = time();
        $delete = $pdo->prepare('DELETE FROM app_sessions WHERE expires_at < ?');
        $delete->execute([$expiredBefore]);

        return $delete->rowCount();
    }
}
