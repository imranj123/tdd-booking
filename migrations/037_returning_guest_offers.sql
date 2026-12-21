-- Phase 8: returning-guest offers. Only widens the list of promotion kinds (nothing removed).
ALTER TABLE promotions MODIFY kind ENUM('code','early_bird','last_minute','long_stay','returning') NOT NULL DEFAULT 'code';
