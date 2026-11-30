\set ON_ERROR_STOP on
BEGIN;
DO $$
BEGIN
    IF current_database() <> 'qa_catalog_load' OR EXISTS (SELECT FROM products)
       OR EXISTS (SELECT FROM orders) THEN
        RAISE EXCEPTION 'Use an empty, migrated qa_catalog_load database';
    END IF;
END $$;

INSERT INTO units(code, name) VALUES ('load-pcs', 'Piece');
INSERT INTO products(slug, name, status, published_at)
SELECT 'load-album-' || n, 'Album load ' || n, 'PUBLISHED', now()
FROM generate_series(1,10000) n;
INSERT INTO products(slug, name, status) VALUES ('load-draft', 'Album load draft', 'DRAFT');
INSERT INTO product_variants(product_id, unit_id, sku, option_key, name, weight_g, rts_enabled, rts_price_amount)
SELECT p.id, u.id, 'LOAD-' || p.id, 'default', p.name, 100, true, 25000
FROM products p CROSS JOIN units u WHERE u.code = 'load-pcs';
COMMIT;
ANALYZE products;
ANALYZE product_variants;
