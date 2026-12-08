-- ================================================================
-- INNOVA-STEAM Migration 019 — Competencias del CNEB y nivel de logro
--
-- Hasta ahora la rúbrica daba puntos (4 criterios × 3 = 12) y de ahí
-- salía un porcentaje y unas estrellas. Eso sirve para que el
-- estudiante entienda su trabajo, pero NO es lo que el docente tiene
-- que escribir en el registro auxiliar ni en el SIAGIE: ahí va una
-- letra, AD / A / B / C, y va POR COMPETENCIA, no por módulo.
--
-- El resultado era que el docente usaba la plataforma toda la semana y
-- el fin de semana igual se sentaba a traducir a mano. Esto cierra ese
-- hueco: cada criterio de rúbrica apunta a una competencia del CNEB, y
-- de la suma de evidencias sale la conclusión descriptiva por
-- competencia.
--
-- El campo cursos.competencias_cneb (texto libre) se queda donde está:
-- sirve para describir el curso en pantalla. Esto es otra cosa — es la
-- competencia como unidad que se califica.
-- ================================================================

SET NAMES utf8mb4;

-- ── 1. Catálogo de competencias ──────────────────────────────────
-- Son las competencias del Currículo Nacional de la Educación Básica
-- que tocan los seis cursos del catálogo, más las dos transversales.
-- Se guardan en una tabla y no en un ENUM ni en un array de PHP porque
-- el CNEB se actualiza y un colegio puede querer desactivar las que no
-- trabaja, sin tocar código.
CREATE TABLE IF NOT EXISTS cneb_competencias (
    id       SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo   VARCHAR(10)  NOT NULL,
    nombre   VARCHAR(255) NOT NULL,
    area     VARCHAR(80)  NOT NULL,
    -- NULL = transversal: se trabaja desde cualquier área.
    curso_id INT UNSIGNED NULL,
    orden    TINYINT UNSIGNED NOT NULL DEFAULT 1,
    activo   TINYINT(1)   NOT NULL DEFAULT 1,
    UNIQUE KEY uk_cneb_codigo (codigo),
    KEY idx_cneb_curso (curso_id, orden),
    CONSTRAINT fk_cneb_curso FOREIGN KEY (curso_id) REFERENCES cursos(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Las competencias se enganchan al curso por slug y no por id: los ids
-- de cursos no son los mismos en una instalación que lleva tiempo
-- corriendo que en una recién creada.
INSERT IGNORE INTO cneb_competencias (codigo, nombre, area, curso_id, orden) VALUES
-- Ciencia y Tecnología
('CT1', 'Indaga mediante métodos científicos para construir sus conocimientos',
        'Ciencia y Tecnología', (SELECT id FROM cursos WHERE slug='ciencia'), 1),
('CT2', 'Explica el mundo físico basándose en conocimientos sobre los seres vivos, materia y energía, biodiversidad, Tierra y universo',
        'Ciencia y Tecnología', (SELECT id FROM cursos WHERE slug='ciencia'), 2),
('CT3', 'Diseña y construye soluciones tecnológicas para resolver problemas de su entorno',
        'Ciencia y Tecnología', (SELECT id FROM cursos WHERE slug='ingenieria'), 1),
-- Matemática
('M1',  'Resuelve problemas de cantidad',
        'Matemática', (SELECT id FROM cursos WHERE slug='matematica'), 1),
('M2',  'Resuelve problemas de regularidad, equivalencia y cambio',
        'Matemática', (SELECT id FROM cursos WHERE slug='matematica'), 2),
('M3',  'Resuelve problemas de forma, movimiento y localización',
        'Matemática', (SELECT id FROM cursos WHERE slug='matematica'), 3),
('M4',  'Resuelve problemas de gestión de datos e incertidumbre',
        'Matemática', (SELECT id FROM cursos WHERE slug='matematica'), 4),
-- Comunicación
('C1',  'Se comunica oralmente en su lengua materna',
        'Comunicación', (SELECT id FROM cursos WHERE slug='comunicacion'), 1),
('C2',  'Lee diversos tipos de textos escritos en su lengua materna',
        'Comunicación', (SELECT id FROM cursos WHERE slug='comunicacion'), 2),
('C3',  'Escribe diversos tipos de textos en su lengua materna',
        'Comunicación', (SELECT id FROM cursos WHERE slug='comunicacion'), 3),
-- Arte y Cultura
('AC1', 'Aprecia de manera crítica manifestaciones artístico-culturales',
        'Arte y Cultura', (SELECT id FROM cursos WHERE slug='arte'), 1),
('AC2', 'Crea proyectos desde los lenguajes artísticos',
        'Arte y Cultura', (SELECT id FROM cursos WHERE slug='arte'), 2),
-- Inglés
('I1',  'Se comunica oralmente en inglés como lengua extranjera',
        'Inglés', (SELECT id FROM cursos WHERE slug='ingles'), 1),
('I2',  'Lee diversos tipos de textos escritos en inglés como lengua extranjera',
        'Inglés', (SELECT id FROM cursos WHERE slug='ingles'), 2),
('I3',  'Escribe diversos tipos de textos en inglés como lengua extranjera',
        'Inglés', (SELECT id FROM cursos WHERE slug='ingles'), 3),
-- Transversales (sin curso: se trabajan desde todas las áreas)
('T1',  'Se desenvuelve en los entornos virtuales generados por las TIC',
        'Competencia transversal', NULL, 1),
('T2',  'Gestiona su aprendizaje de manera autónoma',
        'Competencia transversal', NULL, 2);

-- ── 2. Cada criterio de rúbrica apunta a una competencia ─────────
-- Nullable a propósito: una rúbrica escrita a mano por el docente puede
-- tener un criterio que no corresponde a ninguna competencia (por
-- ejemplo «entregó a tiempo»). Ese criterio sigue sumando al puntaje
-- del módulo pero no entra en la conclusión descriptiva.
ALTER TABLE rubrica_criterios
    ADD COLUMN IF NOT EXISTS competencia_id SMALLINT UNSIGNED NULL AFTER modulo_id;

-- El IF NOT EXISTS va detrás de FOREIGN KEY y no detrás de ADD
-- CONSTRAINT: con la otra forma MariaDB responde un error 1064 de
-- sintaxis que no dice en qué parte está el problema.
ALTER TABLE rubrica_criterios
    ADD CONSTRAINT fk_crit_competencia
        FOREIGN KEY IF NOT EXISTS (competencia_id)
        REFERENCES cneb_competencias(id) ON DELETE SET NULL;

-- ── 3. Mapeo por defecto de la rúbrica del catálogo ──────────────
-- La migración 012 dio a los 35 módulos los mismos cuatro criterios.
-- Aquí se les pone una competencia de arranque para que el registro
-- auxiliar tenga algo que mostrar desde el primer día, igual que 012
-- hizo con la rúbrica. NO es una verdad pedagógica: es un punto de
-- partida y el docente lo corrige desde el editor del módulo.
--
-- Criterios 1 a 3 (responde a la consigna / explica el procedimiento /
-- usa datos o evidencia) van a la competencia principal del curso,
-- porque los tres hablan del producto del área.
UPDATE rubrica_criterios rc
  JOIN modulos m           ON m.id = rc.modulo_id
  JOIN cursos  cu          ON cu.id = m.curso_id
  JOIN cneb_competencias k ON k.codigo = CASE cu.slug
        WHEN 'ciencia'      THEN 'CT1'
        WHEN 'ingenieria'   THEN 'CT3'
        WHEN 'matematica'   THEN 'M1'
        WHEN 'comunicacion' THEN 'C3'
        WHEN 'arte'         THEN 'AC2'
        WHEN 'ingles'       THEN 'I3'
     END
   SET rc.competencia_id = k.id
 WHERE rc.competencia_id IS NULL
   AND rc.orden IN (1, 2, 3);

-- El criterio 4 («se puede leer y seguir»: orden, letra legible,
-- rótulos) no es del área: es cómo el estudiante gestiona su propio
-- trabajo. Va a la transversal, que sí puede evaluarse desde cualquier
-- curso sin ensuciar el registro del área.
UPDATE rubrica_criterios rc
  JOIN cneb_competencias k ON k.codigo = 'T2'
   SET rc.competencia_id = k.id
 WHERE rc.competencia_id IS NULL
   AND rc.orden = 4;
