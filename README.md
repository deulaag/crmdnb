# DNB CRM Comercial

Reconstrução em PHP + MySQL do modelo local do CRM DNB.

## Instalação na VPS (Coolify)

1. No app, em *Environment Variables*, cadastre `DB_HOST` (host interno do MariaDB), `DB_PORT` (3306), `DB_NAME`, `DB_USER`, `DB_PASS` e `APP_KEY` (texto aleatório de 32 caracteres ou mais; não troque depois, pois ele criptografa as credenciais das integrações).
2. Em *Persistent Storage*, monte um volume em `/app/storage` (logos e planilhas importadas).
3. Faça o redeploy e acesse `/install.php`. Informe a senha do banco e crie o administrador. O instalador cria as tabelas, os funis, as linhas de produto e aplica as migrações do banco.
4. Em *Scheduled Tasks*, agende uma vez por dia: `php /app/opportunity_reminders.php`.

`composer.json`, `php.ini` e `Caddyfile` configuram o Railpack (extensões, limites de upload e bloqueio de pastas internas).

## Atualizando uma instalação existente

Depois do redeploy, entre como administrador e abra `/migrations/run.php` para aplicar as migrações pendentes (são somente aditivas). Se houver fluxo do n8n importado, a URL é `https://SEU-DOMINIO/api/saneamento.php`.

## Uso

A interface fica na raiz do domínio; endereços antigos (`/novocrm/...`, `orcamentos.php`, `cronograma.php`, `empresas.php`, `comissoes.php`) redirecionam. Comercial vê apenas os próprios registros, gestor e administrador veem tudo e o perfil leitura só consulta. Configurações, integrações e usuários são exclusivos do administrador.

## Instalação em hospedagem tradicional

1. Publique os arquivos no diretório do subdomínio.
2. Acesse `install.php`.
3. Informe as credenciais do MySQL e crie o administrador.
4. Entre por `login.php`.

Nesse modo o instalador cria `config/database.local.php` no servidor. Esse arquivo contém as credenciais locais do banco, não é versionado e não usa `.env`.

A instalação não cria clientes, contatos, oportunidades, pedidos, visitas ou usuários demonstrativos. Apenas os funis e linhas de produto estruturais do modelo são cadastrados.
