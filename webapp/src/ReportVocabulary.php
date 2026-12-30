<?php

/**
 * Le parole di un rapporto: espressioni di probabilità, fiducia, diffusione,
 * giudizi sulle fonti, sezioni. Le usano la bozza (IntelReport), il documento
 * (ReportDocument) e la pagina.
 */
final class ReportVocabulary
{
    /** ICD 203, tabella delle espressioni di probabilità. */
    public const PROBABILITY = [
        'almost_none' => ['quasi certamente no', '1-5%'],
        'very_unlikely' => ['molto improbabile', '5-20%'],
        'unlikely' => ['improbabile', '20-45%'],
        'even' => ['circa alla pari', '45-55%'],
        'likely' => ['probabile', '55-80%'],
        'very_likely' => ['molto probabile', '80-95%'],
        'almost_certain' => ['quasi certo', '95-99%'],
        'fact' => ['osservato direttamente', '—'],
    ];
    public const CONFIDENCE = [
        'high' => ['alta', 'fonti solide e concordi, poche ipotesi'],
        'moderate' => ['media', 'fonti credibili, ma non bastano o si prestano ad altre letture'],
        'low' => ['bassa', 'fonti scarse, frammentarie o di dubbia qualità'],
    ];
    /** Traffic Light Protocol 2.0 (FIRST): a chi si può far leggere. */
    public const TLP = [
        'TLP:CLEAR' => 'nessun limite di diffusione',
        'TLP:GREEN' => 'solo nella propria comunità, non in pubblico',
        'TLP:AMBER' => 'solo nella propria organizzazione e ai suoi clienti, a chi serve',
        'TLP:AMBER+STRICT' => 'solo nella propria organizzazione, a chi serve',
        'TLP:RED' => 'solo ai destinatari indicati',
    ];
    /** Affidabilità della fonte e credibilità dell'informazione (codice Admiralty). */
    public const RELIABILITY = ['A' => 'completamente affidabile', 'B' => 'di solito affidabile', 'C' => 'abbastanza affidabile', 'D' => 'di solito non affidabile', 'E' => 'inaffidabile', 'F' => 'non giudicabile'];
    public const CREDIBILITY = ['1' => 'confermata da altre fonti', '2' => 'probabilmente vera', '3' => 'forse vera', '4' => 'dubbia', '5' => 'improbabile', '6' => 'non giudicabile'];
    public const SECTIONS = [
        'timeline' => 'Cronologia',
        'objects' => 'Arrivi e partenze di velivoli e navi',
        'captures' => 'Riprese usate e impronte dei file',
        'series' => 'Anomalie nelle serie Sentinel',
        'damage' => 'Danni dal radar',
        'hotspots' => 'Punti di calore',
        'aircraft' => 'Aerei con transponder',
        'ships' => 'Navi dal radar',
        'limits' => 'Metodi e limiti',
    ];
    public const TEXTS = ['question' => 'Domanda', 'summary' => 'In breve', 'gaps' => 'Che cosa non sappiamo', 'outlook' => 'Che cosa tenere d\'occhio'];

    /**
     * Giudizio di partenza su ciascuna fonte, che l'analista può cambiare: di
     * un'agenzia pubblica si conosce il sensore e il trattamento; in una foto
     * caricata a mano no.
     */
    public static function ratingDefaults(): array
    {
        return [
            'sentinel' => ['Copernicus Sentinel', 'A2'], 'esri' => ['Esri World Imagery', 'B2'], 'custom' => ['Altre fonti con attribuzione', 'C3'], 'upload' => ['Immagini caricate senza fonte', 'F6'],
            'firms' => ['NASA FIRMS', 'A2'], 'adsb' => ['Transponder (adsb.lol)', 'B3'],
        ];
    }
}
