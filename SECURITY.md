# Política de seguridad

Este paquete lo usan los sistemas internos de la Municipalidad de Graneros:
autenticación (SSO), segundo factor, datos personales (Ley 21.719) y correo.
Una vulnerabilidad aquí se reparte por todos ellos, así que pedimos que se
reporte **en privado**.

## Cómo reportar una vulnerabilidad

**No abras un issue público, un pull request ni una discusión** con los
detalles de una vulnerabilidad.

Usa el reporte privado de vulnerabilidades de GitHub:

1. Entra a la pestaña **Security** de este repositorio.
2. Pulsa **Report a vulnerability** (o ve directo a
   <https://github.com/Graneros-Municipalidad/laravel-muni-shared/security/advisories/new>).
3. Describe el problema: qué componente afecta, cómo reproducirlo, qué impacto
   tiene y, si lo sabes, en qué versiones aparece.

El reporte queda visible solo para quienes mantienen el repositorio. Lo
seguimos en el mismo aviso privado; si corresponde, ahí mismo se publica el
aviso de seguridad (GitHub Security Advisory) una vez que haya una versión
corregida.

Por favor:

- No accedas, modifiques ni borres datos que no sean tuyos, y no pruebes contra
  los sistemas en producción de la Municipalidad.
- Danos un plazo razonable para corregir antes de publicar los detalles.

## Versiones con soporte

Solo la última versión publicada de la rama `1.x` recibe correcciones de
seguridad. Los sistemas que consumen el paquete deben actualizar a esa versión.

## English

Please report security vulnerabilities **privately** through GitHub's private
vulnerability reporting: go to the **Security** tab of this repository and click
**Report a vulnerability**. Do not open public issues or pull requests with
vulnerability details. Only the latest published `1.x` release receives
security fixes.
