-- Odstránenie zdvojených systémových rolí.
--
-- Systémové role majú company_id = NULL a jedinečný kľúč (company_id, code)
-- v MySQL NULL hodnoty nestráži – každé spustenie wms.sql (aktualizácia
-- databázy) tak pridalo štyri role znova. Ponechá sa najstaršia rola
-- každého kódu, používatelia sa na ňu prepoja a kópie sa zmažú (ich
-- práva zmiznú spolu s nimi). Na databáze bez duplicít nerobí nič.

UPDATE user_companies uc
  JOIN roles d ON d.id = uc.role_id AND d.company_id IS NULL
  JOIN (SELECT code, MIN(id) AS keep_id FROM roles WHERE company_id IS NULL GROUP BY code) k ON k.code = d.code
   SET uc.role_id = k.keep_id
 WHERE d.id <> k.keep_id;

UPDATE roles r
  JOIN (SELECT code, MIN(id) AS keep_id, COUNT(*) AS n FROM roles WHERE company_id IS NULL GROUP BY code) k
    ON k.keep_id = r.id AND k.n > 1
   SET r.perms_version = r.perms_version + 1;

DELETE d FROM roles d
  JOIN (SELECT code, MIN(id) AS keep_id FROM roles WHERE company_id IS NULL GROUP BY code) k ON k.code = d.code
 WHERE d.company_id IS NULL AND d.id <> k.keep_id;
