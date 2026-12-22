ALTER TABLE bookings
  DROP CONSTRAINT bookings_unit_id_time_overlap_excl;

ALTER TABLE bookings
  ADD CONSTRAINT bookings_unit_id_time_overlap_excl
  EXCLUDE USING gist (
    unit_id WITH =,
    tsrange(check_in, check_out + interval '1 hour', '[)') WITH &&
  )
  WHERE (status::text <> ALL (ARRAY['canceled'::text, 'noshow'::text]));
