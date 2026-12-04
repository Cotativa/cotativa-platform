# Cotativa — Proveniência das mídias (Etapa 6)

Data da auditoria: **04/12/2026**. Esta página documenta o que é comprovável pelo conteúdo e pelas fontes públicas, distinguindo **licença do pacote** da **identidade exata dos arquivos**.

## Dot Office: 20 de 20 binários identificados e restaurados

### 18 objetos de mobiliário — Kenney Furniture Kit (CC0)

- Autor: **Kenney**.
- Fonte oficial e licença: https://kenney.nl/assets/furniture-kit — **Creative Commons CC0**.
- Fonte pública de comparação: https://github.com/Hidencod/tge-assets/tree/e5bd31ec8b339b25d66dd5816a21dd517bd1ae87/packs/furniture-kit
- Correspondência: os **18 arquivos** `admin/assets/dot-office/models/furniture/*.glb` da Cotativa têm o **mesmo hash Git blob SHA-1 e mesmo tamanho** dos arquivos com nome idêntico nessa pasta de origem.
- Método: comparação entre inventário da origem privada Cotativa, árvore Git da fonte pública e hash recalculado pelo GitHub ao criar cada blob no repositório público. **18/18 correspondências exatas; nenhuma diferença detectada.**
- A licença está indicada na fonte oficial e já havia atribuição no `admin/assets/THIRD_PARTY_NOTICES.txt`. A evidência individual por arquivo consta de `migration/media-inventory.json`.

### 2 buffers de personagens — Quaternius Universal Base Characters Standard (CC0)

- Autor: **Quaternius**.
- Fonte oficial: https://quaternius.com/packs/universalbasecharacters.html — seção de licença **CC0** e permissão de uso comercial.
- Arquivos originais públicos da versão Standard:
  https://github.com/NafisRayan/Animate-Rigged-Humanoid-No-Blender/tree/5821923af517ac5fdc82505faa92a0d575fc1b1a/Universal%20Base%20Characters%5BStandard%5D/Universal%20Base%20Characters%5BStandard%5D/Base%20Characters/Godot%20-%20UE
- Arquivo de licença que acompanha essa fonte: `Universal Base Characters[Standard]/Universal Base Characters[Standard]/License_Standard.txt`, declarando **CC0 1.0 Universal**.
- `human_female.bin` da Cotativa corresponde exatamente ao `Superhero_Female_FullBody.bin` (SHA Git `6e6507c85a4993e97d31f187b4d0715af300400d`, 990.808 bytes).
- `human_male.bin` corresponde exatamente a `Superhero_Male_FullBody.bin` (SHA Git `54309de6c6ccad823a8ced11056f4013b197b1c6`, 720.076 bytes).
- Os arquivos de descrição `.gltf` já presentes no repositório público foram modificados e não são byte a byte iguais aos arquivos publicados pela Quaternius. **A verificação de igualdade aqui se refere somente aos dois buffers BIN.** A atribuição de origem dos glTF no `THIRD_PARTY_NOTICES.txt` permanece.

## 20 imagens hero WebP — ainda sem prova de direitos de redistribuição

Os 20 arquivos de `assets/img/heroes/` permanecem **fora** do Git público e com `publication_status: pending_rights_review`.

O histórico Git da origem privada os registra na importação `b4d69aa7959a79a0d9df2b6db43afe52a019c59d` de **19/09/2026** (`chore: add Cotativa assets baseline`). Esse histórico indica apenas **quando entraram na origem**, não quem os criou, de onde vieram nem qual licença autoriza redistribuição pública. **Não é suficiente para aprová-los.**

Para cada arquivo, registrar ao menos uma das seguintes evidências comprováveis:
- declaração/autorização do titular dos direitos para publicar e redistribuir;
- fonte original com licença que efetivamente permite publicação comercial, correspondência comprovada e cumprimento dos requisitos;
- substituição por material novo cuja autoria e autorização possam ser documentadas.

Somente após conferir os arquivos, alterar seu `publication_status` para `reviewed_and_approved` e registrar `rights_evidence` individual com fonte, licença/autorização, responsável e data. Não inventar ou preencher automaticamente aprovações de imagens de origem incerta.

## Etapa 7 — Auditoria dos contêineres WebP privados (04/12/2026)

Uma leitura técnica **somente leitura** dos 20 blobs de `assets/img/heroes/` na origem `Cotativa/cotativa-admin` confirmou:

- **20/20 arquivos WEBP válidos como contêiner RIFF**, com apenas o chunk `VP8 ` de pixels em cada arquivo.
- **0/20 chunks de metadados EXIF, XMP, ICCP ou C2PA**. Não há metadados embutidos de fotógrafo, software, licença ou cadeia de geração que possam ser usados como prova de redistribuição.
- Todos os hashes Git do inventário continuam correspondendo aos blobs da origem privada. A origem do commit baseline de 19/09/2026, já mencionada acima, é um **registro de entrada no Git**, não uma prova de autoria.
- **Nenhuma das 20 imagens foi marcada como aprovada**, copiada para o público ou incluída em `deploy/release.json`.

A ausência de metadados **não prova violação**; a ausência de evidência de licença **não autoriza** redistribuição. Não é adequado usar o nome do arquivo ou a aparência como declaração de direitos.

### Fallback para site de serviços sem a mídia

Em `templates/service.php`, uma página de serviço agora confirma que a imagem `.webp` existe no filesystem local antes de referenciá-la no CSS. Quando ela não existe, exibe o componente visual `service-hero-orbit` já existente no tema. Se a versão desktop existir, mas a versão mobile não, reutiliza a desktop, sem gerar URLs inexistentes.

O verificador aceita apenas nomes locais `[a-z0-9-]+.webp` e rejeita caminhos arbitrários, arquivos vazios e links simbólicos. O fallback **não elimina** imagens já presentes na hospedagem: o mesmo template continua exibindo as WebP originais quando os arquivos locais existem.

Esse ajuste é uma correção de **resiliência visual** e **não é autorização de publicação**. Os 20 arquivos continuam fora do repositório público e o gerador de release permanece bloqueado por direitos e completude.

### Próximos caminhos comprováveis

1. Documentar autoria/cessão/licença por arquivo original, com evidência do criador e permissão de republicação; ou
2. Substituir as 20 mídias por novos materiais próprios ou de licença comercial inequívoca, registrar a origem, imagem, hash e revisão **sem copiar** a imagem antiga.

Não é correto atribuir licença às imagens existentes com base apenas no histórico de commit ou metadados ausentes.

## Política de liberação

O inventário final do Git público compreende **57 binários**: 17 de identidade visual, 20 do Dot Office aprovados nesta etapa e **20 imagens hero pendentes**.

O modo `python3 scripts/migration_assets_guard.py` confere a integridade dos arquivos já publicados. O modo `--release-check` e `scripts/public_release_preflight.py --mode write` continuam **bloqueando** a criação de uma release incompleta.

A recuperação técnica dos modelos não constitui autorização para ativar deploy, baixar conteúdos privados ou modificar a Cotativa em produção. Uma licença de pacote não substitui verificação do arquivo: este registro documenta a checagem byte a byte efetuada para os 20 modelos 3D.
