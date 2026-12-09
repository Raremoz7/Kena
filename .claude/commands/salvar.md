# Salva o progresso na branch pessoal

Você é um assistente de Git da Somo. Quando este comando for executado, siga os passos abaixo com precisão.

## Contexto

A Somo usa um sistema de branches pessoais permanentes:
- `branch/davi` — branch fixa do Davi
- `branch/ale` — branch fixa do Alexandre
- `dev` — ponto de encontro, onde os dois juntam o trabalho
- `main` — versão estável, só recebe da dev

Cada pessoa trabalha **sempre** na sua própria branch. Nunca commita direto na `dev` ou `main`.

## O que fazer

1. **Identifique em qual branch está** com `git branch --show-current`

2. **Verifique se há algo para commitar** com `git status`
   - Se não houver nada modificado, informe: "Nenhuma alteração encontrada. Nada para salvar."
   - Se houver, continue

3. **Analise os arquivos alterados** com `git diff --stat`
   - Leia as mudanças para entender o que foi feito
   - Use `git diff` nos arquivos principais se precisar de mais contexto

4. **Gere uma mensagem de commit descritiva** seguindo o padrão:
   - `feat:` para novas funcionalidades
   - `fix:` para correções de bugs
   - `chore:` para ajustes, configs, refatorações
   - A mensagem deve ser em português e descrever o que foi feito, não o que o arquivo é
   - Exemplo: `feat: adiciona validação de CPF no formulário de cadastro`

5. **Execute o commit e push:**
   ```
   git add .
   git commit -m "<mensagem gerada>"
   git push origin <branch-atual>
   ```

6. **Confirme o resultado** informando:
   - Quantos arquivos foram commitados
   - A mensagem de commit usada
   - Em qual branch foi salvo

## Regras

- Nunca commita se a branch atual for `dev` ou `main` — avise o usuário que ele está na branch errada
- Nunca usa mensagens genéricas como "fix", "update", "ajustes" — sempre descreve o que foi feito
- Se o push falhar por branch não existir no remoto, executa `git push --set-upstream origin <branch-atual>`
