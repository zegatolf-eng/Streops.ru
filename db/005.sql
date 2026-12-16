UPDATE preferences
SET value=JSON_SET(value,'$.version',1)
WHERE name='song-taste' AND JSON_TYPE(value)='OBJECT'
  AND JSON_EXTRACT(value,'$.version') IS NULL;
