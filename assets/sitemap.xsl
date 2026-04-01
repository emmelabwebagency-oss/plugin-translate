<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="2.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"
    xmlns:xhtml="http://www.w3.org/1999/xhtml"
    exclude-result-prefixes="sitemap xhtml">

  <xsl:output method="html" version="1.0" encoding="UTF-8" indent="yes"/>

  <xsl:template match="/">
    <html lang="it">
      <head>
        <meta charset="UTF-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1"/>
        <title>Sitemap XML</title>
        <style>
          * { box-sizing: border-box; margin: 0; padding: 0; }
          body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; font-size: 14px; color: #333; background: #f5f5f5; }
          #header { background: #1d4ed8; color: #fff; padding: 20px 30px; }
          #header h1 { font-size: 1.4em; font-weight: 600; }
          #header p { font-size: 0.85em; margin-top: 4px; opacity: 0.85; }
          #header a { color: #93c5fd; text-decoration: none; font-size: 0.85em; }
          #header a:hover { text-decoration: underline; }
          #content { max-width: 1100px; margin: 24px auto; padding: 0 20px 40px; }
          .stats { background: #fff; border-radius: 8px; padding: 14px 20px; margin-bottom: 20px; border: 1px solid #e5e7eb; display: flex; align-items: center; gap: 8px; font-size: 0.9em; color: #555; }
          .stats strong { color: #1d4ed8; font-size: 1.1em; }
          table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 8px; overflow: hidden; border: 1px solid #e5e7eb; box-shadow: 0 1px 3px rgba(0,0,0,0.06); }
          thead tr { background: #1d4ed8; color: #fff; }
          thead th { padding: 12px 16px; text-align: left; font-weight: 600; font-size: 0.85em; text-transform: uppercase; letter-spacing: 0.05em; }
          tbody tr { border-bottom: 1px solid #f0f0f0; }
          tbody tr:last-child { border-bottom: none; }
          tbody tr:hover { background: #f8faff; }
          tbody td { padding: 11px 16px; font-size: 0.88em; vertical-align: middle; }
          td.url a { color: #1d4ed8; text-decoration: none; word-break: break-all; }
          td.url a:hover { text-decoration: underline; }
          td.lastmod { color: #666; white-space: nowrap; }
          td.hreflang { color: #888; font-size: 0.82em; }
          td.hreflang span { display: inline-block; background: #eff6ff; color: #1d4ed8; border-radius: 4px; padding: 2px 7px; margin: 2px 2px 2px 0; font-weight: 500; }
          @media (max-width: 600px) {
            thead th.lastmod, thead th.hreflang, td.lastmod, td.hreflang { display: none; }
          }
        </style>
      </head>
      <body>
        <div id="header">
          <h1>Sitemap XML — Versione tradotta</h1>
          <p>Generata da <strong>WP AutoTranslate</strong> · <a href="/sitemap_index.xml">← Indice Sitemap</a></p>
        </div>
        <div id="content">
          <div class="stats">
            Questa sitemap XML contiene <strong><xsl:value-of select="count(sitemap:urlset/sitemap:url)"/></strong> URL.
          </div>
          <table>
            <thead>
              <tr>
                <th class="url">URL</th>
                <th class="lastmod">Ultima mod.</th>
                <th class="hreflang">hreflang</th>
              </tr>
            </thead>
            <tbody>
              <xsl:for-each select="sitemap:urlset/sitemap:url">
                <tr>
                  <td class="url">
                    <a href="{sitemap:loc}" target="_blank"><xsl:value-of select="sitemap:loc"/></a>
                  </td>
                  <td class="lastmod">
                    <xsl:value-of select="sitemap:lastmod"/>
                  </td>
                  <td class="hreflang">
                    <xsl:for-each select="xhtml:link">
                      <span><xsl:value-of select="@hreflang"/></span>
                    </xsl:for-each>
                  </td>
                </tr>
              </xsl:for-each>
            </tbody>
          </table>
        </div>
      </body>
    </html>
  </xsl:template>

</xsl:stylesheet>
