<?php

/**
 * Trova le scritture fatte mentre la stessa connessione ha una lettura a metà
 * (fetch o fetchColumn senza chiudere). Con il registro WAL falliscono con
 * "database is locked", senza attesa, se nel frattempo ha scritto un altro
 * processo: un difetto che si vede solo sotto carico. Qui, a ogni test.
 */
final class OpenReads extends PDOStatement
{
    /** @var string[] scritture trovate nel test in corso */
    public static array $found = [];
    /** @var array<int,string> letture a metà aperte fuori da una transazione => dove */
    private static array $open = [];

    private function __construct(private PDO $db)
    {
    }

    public function execute(?array $params = null): bool
    {
        $me = spl_object_id($this);
        unset(self::$open[$me]);
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $this->queryString) && self::$open) {
            self::$found[] = 'scrittura in ' . self::where() . ' con una lettura aperta in ' . implode(', ', self::$open);
        }
        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        return $this->note(parent::fetch($mode, $orientation, $offset));
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->note(parent::fetchColumn($column));
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        unset(self::$open[spl_object_id($this)]);
        return parent::fetchAll($mode, ...$args);
    }

    public function closeCursor(): bool
    {
        unset(self::$open[spl_object_id($this)]);
        return parent::closeCursor();
    }

    public function __destruct()
    {
        unset(self::$open[spl_object_id($this)]);
    }

    /** Dentro una transazione aperta con il lock di scrittura una lettura a metà non fa danni. */
    private function note(mixed $row): mixed
    {
        if ($row === false) {
            unset(self::$open[spl_object_id($this)]);
        } elseif (!$this->db->inTransaction()) {
            self::$open[spl_object_id($this)] = self::where();
        }
        return $row;
    }

    /** Il primo punto fuori da questa classe. */
    private static function where(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['file']) && $frame['file'] !== __FILE__) {
                return basename($frame['file']) . ':' . $frame['line'];
            }
        }
        return '?';
    }
}
