-- =====================================================================
--  Revízia 17. 11. 2026 – opravy dát po chybách v kóde
-- =====================================================================

-- Príjemky, ktoré odkazujú na už neexistujúcu objednávku (kedysi sa
-- dala zmazať aj s naviazanou príjemkou). Väzba sa uvoľní, aby sa dal
-- založiť cudzí kľúč fk_doc_order.
UPDATE `documents` d
  LEFT JOIN `orders` o ON o.id = d.order_id
   SET d.order_id = NULL
 WHERE d.order_id IS NOT NULL AND o.id IS NULL;

-- Blokovania z reklamácií sa kvôli preklepu ukladali bez väzby na
-- reklamáciu (claim_id = NULL). Dôvod však vždy znie „Reklamácia <číslo>",
-- takže väzbu vieme spoľahlivo doplniť.
UPDATE `stock_blocks` sb
  JOIN `claims` c ON c.company_id = sb.company_id
                 AND sb.reason = CONCAT('Reklamácia ', c.number)
   SET sb.claim_id = c.id
 WHERE sb.claim_id IS NULL;
