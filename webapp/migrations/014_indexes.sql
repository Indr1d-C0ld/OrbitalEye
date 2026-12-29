-- Un indice per ogni chiave esterna che non ne aveva: eliminare una ripresa,
-- uno studio o una pianificazione rileggeva per intero queste tabelle.
CREATE INDEX IF NOT EXISTS idx_comparisons_capture_a ON comparisons(capture_a_id);
CREATE INDEX IF NOT EXISTS idx_comparisons_capture_b ON comparisons(capture_b_id);
CREATE INDEX IF NOT EXISTS idx_annotations_capture ON annotations(capture_id);
CREATE INDEX IF NOT EXISTS idx_annotations_comparison ON annotations(comparison_id);
CREATE INDEX IF NOT EXISTS idx_manual_cp_capture_b ON manual_control_points(capture_b_id);
CREATE INDEX IF NOT EXISTS idx_scheduled_downloads_capture ON scheduled_downloads(last_capture_id);
CREATE INDEX IF NOT EXISTS idx_alerts_capture ON alerts(capture_id);
CREATE INDEX IF NOT EXISTS idx_alerts_schedule ON alerts(schedule_id);
CREATE INDEX IF NOT EXISTS idx_publications_study ON publications(study_id);
CREATE INDEX IF NOT EXISTS idx_detection_reviews_study ON detection_reviews(study_id);
CREATE INDEX IF NOT EXISTS idx_known_browsers_user ON known_browsers(user_id);

-- Una zona per area e per studio (vedi StudyZone::create). Fra due uguali resta
-- la prima; il nuovo indice serve anche alle ricerche per studio.
DELETE FROM study_zones WHERE id NOT IN (SELECT MIN(id) FROM study_zones GROUP BY study_id, polygon_json);
CREATE UNIQUE INDEX IF NOT EXISTS idx_study_zones_area ON study_zones(study_id, polygon_json);
DROP INDEX IF EXISTS idx_study_zones_study;
