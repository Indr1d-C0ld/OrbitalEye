<?php

/** Un rilevamento (Detection) come esce dal server. */
final class DetectionView
{
    /**
     * Rilevamento come lo riceve la pagina: senza i vettori (qualche KB per
     * oggetto, servono solo al server) e, per aerei ed elicotteri, con i
     * tipi più simili della libreria visiva (VisualLibrary::annotate).
     */
    public static function forClient(?array $det): ?array
    {
        if (!$det) {
            return null;
        }
        $det = VisualLibrary::annotate($det);
        unset($det['embeddings'], $det['visual_cache']);
        return $det;
    }
}
