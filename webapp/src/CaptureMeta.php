<?php

/**
 * Metadati di una ripresa: ciò che si sa dell'immagine oltre alle colonne della
 * tabella captures (area, scala, provenienza, file che l'accompagnano).
 *
 * È l'unico punto che ne conosce la forma. Nel database sono un oggetto JSON
 * (captures.meta_json) cresciuto negli anni: qui si decide che cosa vale un
 * campo assente, vuoto o rovinato, e chi legge riceve valori già controllati.
 * A scrivere la colonna è solo Capture. Non dipende da nessun'altra classe.
 */
final class CaptureMeta
{
    /**
     * Tutti i campi, con chi li scrive. Uno nuovo si aggiunge qui e gli si dà
     * un metodo: encode() segnala quelli che non conosce.
     */
    public const FIELDS = [
        // Dove. bbox è [minLon, minLat, maxLon, maxLat], prima della rotazione.
        'bbox', 'rotation', 'rotation_model',
        'fetch_aabb',             // area scaricata, da cui si è ritagliato il rettangolo ruotato
        'mpp_x', 'mpp_y',         // scala ereditata dalla sorgente (DerivedCapture)
        'crop',                   // ritaglio, in frazioni della sorgente (Capture::geoMetaForDerived)
        // Da dove.
        'source_capture_id', 'deleted_source', // la sorgente di una copia, e ciò che ne resta se è stata eliminata
        'source', 'fetched_at', 'date_from', 'date_to',
        's1_pass', 's2_pass',     // passaggio Sentinel dal catalogo (ImageryCatalog)
        'esri_imagery', 'esri_imagery_error', 'wayback', // acquisizioni Esri e versione storica
        'tile_source', 'tile_archive', 'geotiff', 'original_filename', 'attribution',
        // File che accompagnano l'immagine (vedi files).
        'nir_relative_path', 'nir_gain', 'swir_relative_path', 'original',
        // Filtri con cui è stata elaborata (Enhancement).
        'steps',
    ];

    /** File oltre all'immagine: ruolo nella catena di custodia => dove sta nel JSON. */
    private const FILES = [
        'original' => ['original', 'relative_path'],
        'nir' => ['nir_relative_path'],
        'original_nir' => ['original', 'nir_relative_path'],
        'swir' => ['swir_relative_path'],
        'original_swir' => ['original', 'swir_relative_path'],
    ];

    private function __construct(private readonly array $raw)
    {
    }

    /** Da una riga di captures; senza metadati, o rovinati, è vuoto. */
    public static function of(array $capture): self
    {
        $raw = json_decode($capture['meta_json'] ?? '', true);
        return new self(is_array($raw) ? $raw : []);
    }

    public static function from(array $fields): self
    {
        return new self($fields);
    }

    /** Per la colonna meta_json; null se non c'è niente da dire. */
    public static function encode(?array $fields): ?string
    {
        if ($unknown = array_diff(array_keys($fields ?? []), self::FIELDS)) {
            // Si salva lo stesso: per un nome non si perde una ripresa già scaricata.
            trigger_error('Metadati di una ripresa con campi che CaptureMeta non conosce: ' . implode(', ', $unknown), E_USER_WARNING);
        }
        return $fields ? json_encode($fields) : null;
    }

    /** I campi indicati, come sono scritti: per conservarli altrove. */
    public function only(string ...$fields): array
    {
        return array_intersect_key($this->raw, array_flip($fields));
    }

    public function without(string ...$fields): array
    {
        return array_diff_key($this->raw, array_flip($fields));
    }

    // ---------- Dove ----------

    /** @return float[]|null [minLon, minLat, maxLon, maxLat] */
    public function bbox(): ?array
    {
        $b = $this->raw['bbox'] ?? null;
        return is_array($b) && count($b) === 4 ? array_map('floatval', array_values($b)) : null;
    }

    /** Gradi in senso orario, come sulla mappa. */
    public function rotation(): float
    {
        return (float) ($this->raw['rotation'] ?? 0);
    }

    /** Null per le riprese ruotate nello spazio dei gradi (vedi Geo::ROTATION_MODEL). */
    public function rotationModel(): ?string
    {
        return $this->raw['rotation_model'] ?? null;
    }

    /** Riferimento geografico proprio, nella forma usata ovunque (vedi Capture::resolveGeoRef). */
    public function geoRef(): ?array
    {
        $bbox = $this->bbox();
        return $bbox ? ['bbox' => $bbox, 'rotation' => $this->rotation(), 'rotation_model' => $this->rotationModel()] : null;
    }

    /** Area davvero scaricata, se è più ampia di bbox. */
    public function fetchedArea(): ?array
    {
        return $this->raw['fetch_aabb'] ?? null;
    }

    /** @return array{x:float, y:float, w:float, h:float}|null */
    public function crop(): ?array
    {
        return ($this->raw['crop'] ?? null) ?: null;
    }

    /**
     * Metri per pixel di un'immagine di queste dimensioni: quelli ereditati
     * dalla sorgente, o quelli dell'area.
     *
     * @return array{mpp_x:float, mpp_y:float}|null
     */
    public function scale(mixed $width, mixed $height): ?array
    {
        if (isset($this->raw['mpp_x'], $this->raw['mpp_y'])) {
            return ['mpp_x' => (float) $this->raw['mpp_x'], 'mpp_y' => (float) $this->raw['mpp_y']];
        }
        $bbox = $this->bbox();
        if (!$bbox || !$width || !$height) {
            return null;
        }
        [$minLon, $minLat, $maxLon, $maxLat] = $bbox;
        $lat = ($minLat + $maxLat) / 2;
        $lon = ($minLon + $maxLon) / 2;
        return [
            'mpp_x' => self::meters($lat, $minLon, $lat, $maxLon) / (int) $width,
            'mpp_y' => self::meters($minLat, $lon, $maxLat, $lon) / (int) $height,
        ];
    }

    /** Distanza sulla sfera (haversine). */
    private static function meters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $rad = fn(float $d): float => $d * M_PI / 180;
        $a = sin($rad($lat2 - $lat1) / 2) ** 2 + cos($rad($lat1)) * cos($rad($lat2)) * sin($rad($lon2 - $lon1) / 2) ** 2;
        return 2 * 6371000.0 * atan2(sqrt($a), sqrt(1 - $a));
    }

    // ---------- Da dove ----------

    /** Ripresa da cui questa è stata copiata o ritagliata. */
    public function sourceId(): ?int
    {
        return empty($this->raw['source_capture_id']) ? null : (int) $this->raw['source_capture_id'];
    }

    /** Ciò che resta di una sorgente eliminata (vedi Capture::source). */
    public function deletedSource(): ?array
    {
        $kept = $this->raw['deleted_source'] ?? null;
        return is_array($kept) ? $kept : null;
    }

    public function s1Pass(): ?array
    {
        return $this->raw['s1_pass'] ?? null;
    }

    public function s2Pass(): ?array
    {
        return $this->raw['s2_pass'] ?? null;
    }

    /** Il passaggio Sentinel, di qualunque dei due satelliti. */
    public function pass(): ?array
    {
        return $this->s2Pass() ?? $this->s1Pass();
    }

    /** Periodo di un vecchio mosaico Sentinel; per un passaggio solo, due volte lo stesso giorno. */
    public function period(): array
    {
        return [$this->raw['date_from'] ?? null, $this->raw['date_to'] ?? null];
    }

    /** Giorno dello scaricamento, AAAA-MM-GG. */
    public function fetchedOn(): ?string
    {
        return empty($this->raw['fetched_at']) ? null : substr((string) $this->raw['fetched_at'], 0, 10);
    }

    /** Acquisizioni delle immagini Esri (vedi EsriImageryMetadata::query). */
    public function esriImagery(): ?array
    {
        return $this->raw['esri_imagery'] ?? null;
    }

    /** Risoluzione dell'acquisizione Esri prevalente, in metri. */
    public function esriResolution(): ?float
    {
        $r = (float) ($this->raw['esri_imagery']['acquisitions'][0]['resolution_m'] ?? 0);
        return $r > 0 ? $r : null;
    }

    /** Versione storica di Esri: {release, release_date, zoom}. */
    public function wayback(): ?array
    {
        return $this->raw['wayback'] ?? null;
    }

    public function tileSourceName(): ?string
    {
        $name = $this->raw['tile_source']['name'] ?? null;
        return $name ? (string) $name : null;
    }

    /** Dati letti dal GeoTIFF importato (vedi GeoTiff::run). */
    public function geotiff(): ?array
    {
        return ($this->raw['geotiff'] ?? null) ?: null;
    }

    /** Importata da un archivio di tasselli o da un GeoTIFF, non scaricata. */
    public function isImported(): bool
    {
        return !empty($this->raw['tile_archive']) || $this->geotiff();
    }

    /** Nome del file caricato o importato dall'analista. */
    public function filename(): string
    {
        return (string) ($this->raw['original_filename'] ?? $this->raw['geotiff']['filename'] ?? '');
    }

    /** Fonte dichiarata dall'analista, o quella della fonte a tasselli. */
    public function attribution(): string
    {
        return (string) ($this->raw['attribution'] ?? '');
    }

    /** Filtri applicati. */
    public function steps(): array
    {
        $steps = $this->raw['steps'] ?? null;
        return is_array($steps) ? $steps : [];
    }

    // ---------- File ----------

    /** @return array<string,string> ruolo => percorso relativo, senza l'immagine principale */
    public function files(): array
    {
        $files = [];
        foreach (self::FILES as $role => $keys) {
            $path = $this->raw;
            foreach ($keys as $key) {
                $path = is_array($path) ? ($path[$key] ?? null) : null;
            }
            if (is_string($path) && $path !== '') {
                $files[$role] = $path;
            }
        }
        return $files;
    }

    /** Coppia Rosso+NIR di una ripresa Sentinel-2. */
    public function nir(): ?string
    {
        return $this->files()['nir'] ?? null;
    }

    /** Null per le riprese salvate prima che il guadagno si registrasse. */
    public function nirGain(): ?float
    {
        return isset($this->raw['nir_gain']) ? (float) $this->raw['nir_gain'] : null;
    }

    /** Terna a onde corte. */
    public function swir(): ?string
    {
        return $this->files()['swir'] ?? null;
    }

    /** Espressione SQL: quanti file, oltre all'immagine, nomina la colonna meta_json indicata. */
    public static function countFilesSql(string $column): string
    {
        $terms = array_map(fn($keys) => "(json_extract($column, '$." . implode('.', $keys) . "') IS NOT NULL)", self::FILES);
        return "CASE WHEN json_valid($column) THEN " . implode(' + ', $terms) . ' ELSE 0 END';
    }
}
