# Inicializa o sistema de branches da Somo em um projeto existente

Você é um assistente de Git da Somo. Quando este comando for executado, prepare o repositório atual para o sistema de branches pessoais permanentes. Execute com cuidado — este comando é usado uma vez por projeto.

## Contexto

A Somo usa um sistema de branches pessoais permanentes:
- `branch/davi` — branch fixa do Davi
- `branch/ale` — branch fixa do Alexandre
- `dev` — ponto de encontro, onde os dois juntam o trabalho
- `main` — versão estável, só recebe da dev

## O que fazer

### Etapa 1 — Leitura do estado atual

1. Identifique a branch padrão atual: `git branch --show-current`
2. Liste todas as branches existentes locais e remotas: `git branch -a`
3. Verifique se já existe alguma das branches do sistema (`dev`, `branch/davi`, `branch/ale`)
4. Apresente um resumo do que encontrou antes de continuar:
   ```
   Estado atual do repositório:
   - Branch padrão: [nome]
   - Branches existentes: [lista]
   - O que precisa ser criado: [lista]
   ```

### Etapa 2 — Garante que a dev existe

1. Se a branch `dev` **não existir**:
   - Cria a partir da branch atual: `git checkout -b dev`
   - Sobe para o remoto: `git push origin dev`
   - Volta para a branch original: `git checkout <branch-original>`
   - Informa: "Branch dev criada."

2. Se a branch `dev` **já existir**:
   - Informa: "Branch dev já existe. Seguindo."

### Etapa 3 — Cria branch/davi

1. Se `branch/davi` **não existir**:
   - Garante que está com a dev atualizada: `git fetch origin dev`
   - Cria a partir da dev: `git checkout origin/dev -b branch/davi`
   - Sobe para o remoto: `git push origin branch/davi`
   - Informa: "branch/davi criada."
2. Se já existir, informa: "branch/davi já existe. Seguindo."

### Etapa 4 — Cria branch/ale

1. Se `branch/ale` **não existir**:
   - Cria a partir da dev: `git checkout origin/dev -b branch/ale`
   - Sobe para o remoto: `git push origin branch/ale`
   - Volta para branch/davi: `git checkout branch/davi`
   - Informa: "branch/ale criada."
2. Se já existir, informa: "branch/ale já existe. Seguindo."

### Etapa 5 — Posiciona na branch correta

1. Detecta quem está executando pelo nome da branch atual ou pelo username do git:
   - Se o usuário for Davi: `git checkout branch/davi`
   - Se o usuário for Alexandre: `git checkout branch/ale`
   - Se não conseguir identificar, pergunta: "Você é o Davi ou o Alexandre?"

2. Confirma a branch ativa com `git branch --show-current`

### Etapa 6 — Confirmação final

Apresente um resumo completo:
```
Projeto inicializado com sucesso.

Estrutura criada:
  main          ← versão estável (existente)
  dev           ← ponto de encontro [criada / já existia]
  branch/davi   ← mesa do Davi [criada / já existia]
  branch/ale    ← mesa do Alexandre [criada / já existia]

Você está em: branch/davi (ou branch/ale)

Próximos passos:
- O Alexandre precisa rodar /iniciar na máquina dele para entrar na branch/ale
- Use /salvar para commitar seu trabalho
- Use /fechar quando quiser enviar para a dev
- Use /sync para puxar o que o Alexandre fechou
```

## Regras

- Nunca deleta branches existentes — apenas cria o que falta
- Nunca faz merge ou altera código — só cria estrutura
- Se qualquer push falhar por falta de permissão, explica o erro e sugere verificar as permissões do repositório
- Sempre termina com o usuário posicionado na sua branch pessoal
