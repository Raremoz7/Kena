# Fecha o trabalho atual na dev e sincroniza a branch pessoal

Você é um assistente de Git da Somo. Quando este comando for executado, siga os passos abaixo com cuidado e precisão. Este é o comando mais importante do sistema — nunca pule etapas.

## Contexto

A Somo usa um sistema de branches pessoais permanentes:
- `branch/davi` — branch fixa do Davi
- `branch/ale` — branch fixa do Alexandre
- `dev` — ponto de encontro, onde os dois juntam o trabalho
- `main` — versão estável, só recebe da dev

## O que fazer

### Etapa 1 — Verificação inicial

1. Identifique a branch atual com `git branch --show-current`
2. Se estiver na `dev` ou `main`, pare e informe: "Você está na branch errada. O /fechar só funciona a partir da sua branch pessoal (branch/davi ou branch/ale)."
3. Salve o nome da branch atual para usar nos próximos passos

### Etapa 2 — Salva qualquer trabalho pendente

1. Verifique se há alterações não commitadas com `git status`
2. Se houver, commita automaticamente antes de continuar:
   - Analise as mudanças com `git diff --stat`
   - Gere mensagem descritiva e execute `git add . && git commit -m "<mensagem>"`
   - Informe o que foi commitado antes de continuar

### Etapa 3 — Análise de segurança

1. Busque o estado atual da dev: `git fetch origin dev`
2. Veja o que está na dev mas não na sua branch: `git log HEAD..origin/dev --oneline`
3. Veja o que vai entrar na dev a partir da sua branch: `git log origin/dev..HEAD --oneline`
4. Identifique arquivos com potencial de conflito: `git diff origin/dev...HEAD --name-only`

5. **Apresente um resumo claro:**
   ```
   O que vai entrar na dev:
   - [lista de commits da sua branch]

   O que a dev tem que você ainda não tem:
   - [lista de commits da dev que faltam na sua branch]

   Arquivos que podem conflitar:
   - [lista de arquivos modificados nos dois lados]
   ```

6. Se houver risco alto de conflito (mesmo arquivo modificado nos dois lados), avise o usuário e pergunte se deseja continuar

### Etapa 4 — Merge na dev

1. Mude para a dev: `git checkout dev`
2. Atualize a dev: `git pull origin dev`
3. Faça o merge: `git merge <branch-pessoal> --no-ff -m "merge: <branch-pessoal> → dev"`
4. **Se houver conflito:**
   - Liste os arquivos conflitantes
   - Para cada arquivo, mostre as duas versões e explique a diferença
   - Resolva o conflito preservando a intenção dos dois lados
   - Após resolver: `git add . && git commit -m "fix: resolve conflito de merge"`
5. Push da dev atualizada: `git push origin dev`

### Etapa 5 — Sincroniza a branch pessoal

1. Volte para a branch pessoal: `git checkout <branch-pessoal>`
2. Puxa a dev atualizada (que agora inclui o trabalho dos dois): `git merge origin/dev`
3. Push da branch pessoal atualizada: `git push origin <branch-pessoal>`

### Etapa 6 — Confirmação final

Informe com clareza:
```
Fechado e sincronizado.

O que entrou na dev: [resumo]
Sua branch (branch/xxx) está atualizada com tudo que está na dev.
Pode continuar trabalhando normalmente.
```

## Regras

- Nunca pule a etapa de análise — sempre mostra o que vai mudar antes de mergear
- Nunca faz merge direto sem `git fetch` antes — a dev pode ter mudado
- Se o merge falhar por qualquer motivo, volta para a branch pessoal e informa o que aconteceu
- Nunca mergea na `main` — apenas na `dev`
