<?php

return [
    [
        'date' => '2026-12-05',
        'version' => '0.2.0-beta',
        'badge' => 'Beta',
        'title' => 'Uma nova fase do Finba.se',
        'featured' => true,
        'featured_label' => 'Nova beta pública',
        'featured_summary' => 'Organize suas finanças em contas separadas e compartilhe aquelas que você administra com outras pessoas.',
        'groups' => [
            [
                'title' => 'Contas financeiras compartilhadas',
                'items' => [
                    ['type' => 'added', 'text' => 'Crie várias contas financeiras, preserve sua conta pessoal e convide outras pessoas para administrar finanças em conjunto. Os dados de cada conta ficam isolados.'],
                    ['type' => 'added', 'text' => 'Administradores gerenciam convites, participantes e configurações da conta. Participantes autorizados podem operar os registros compartilhados.'],
                    ['type' => 'added', 'text' => 'Nas contas compartilhadas, consulte quem fez a última alteração nos detalhes dos registros financeiros.'],
                ],
            ],
            [
                'title' => 'Contribuições religiosas',
                'items' => [
                    ['type' => 'added', 'text' => 'Ative o acompanhamento opcional de dízimos, ofertas e primícias, defina categorias para as contribuições e indique quais receitas e despesas entram na base do dízimo.'],
                    ['type' => 'added', 'text' => 'Acompanhe valores pendentes e movimentações reservadas para cada cálculo. Registre entregas parciais ou integrais e consulte o histórico.'],
                    ['type' => 'added', 'text' => 'Quem acompanha ofertas pode exibir uma meta voluntária de 10%.'],
                ],
            ],
            [
                'title' => 'Experiência do usuário',
                'items' => [
                    ['type' => 'changed', 'text' => 'A configuração inicial e as preferências da conta agora agrupam as opções de contribuição por finalidade e mostram as opções conforme os recursos ativados.'],
                    ['type' => 'added', 'text' => 'Alterne entre suas contas pelo menu do painel. Os links continuam limpos e a última conta autorizada pode ser restaurada na próxima visita.'],
                    ['type' => 'added', 'text' => 'Cadastre uma pessoa diretamente no formulário da movimentação e continue de onde parou.'],
                ],
            ],
            [
                'title' => 'Infraestrutura e arquitetura',
                'items' => [
                    ['type' => 'changed', 'text' => 'A aplicação foi atualizada para Laravel 13 e Filament 5 e é empacotada com FrankenPHP e Docker.'],
                    ['type' => 'added', 'text' => 'A configuração de operação no Coolify usa Redis para sessões, cache e coordenação de operações entre instâncias.'],
                ],
            ],
            [
                'title' => 'Segurança e confiabilidade',
                'items' => [
                    ['type' => 'changed', 'text' => 'O PostgreSQL ajuda a prevenir vínculos entre contas e a preservar a integridade dos registros financeiros.'],
                    ['type' => 'fixed', 'text' => 'Operações simultâneas e reenvios são tratados para evitar reservas e entregas duplicadas. Formulários abertos antes de uma troca de conta precisam ser recarregados.'],
                    ['type' => 'internal', 'visibility' => 'authenticated', 'text' => 'Ao entrar novamente, a última conta é restaurada somente se você ainda tiver acesso.'],
                    ['type' => 'changed', 'text' => 'A suíte da beta passou com 314 testes e 1.578 asserções, incluindo isolamento entre contas, permissões, cálculos e entregas de contribuições.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-12-01',
        'version' => null,
        'title' => 'Plataforma geográfica independente',
        'featured' => true,
        'featured_label' => 'Marco arquitetural',
        'featured_summary' => 'A integração com a API Geo independente consolidou a separação iniciada em julho.',
        'groups' => [
            [
                'title' => 'Localização',
                'items' => [
                    ['type' => 'changed', 'text' => 'O Finba.se passou a consumir um serviço geográfico independente para consultar países, regiões e cidades, usados no perfil e nos cadastros.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-07-15',
        'version' => '0.1.0-beta',
        'badge' => 'Beta',
        'title' => 'Primeira versão beta',
        'groups' => [
            [
                'title' => 'Lançamento',
                'items' => [
                    ['type' => 'added', 'text' => 'A primeira beta foi publicada com painel financeiro, movimentações, categorias, pessoas e login com Google.'],
                    ['type' => 'added', 'text' => 'O aplicativo passou a oferecer um canal para enviar problemas e sugestões e uma página com informações sobre o projeto.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-07-14',
        'version' => null,
        'title' => 'Parcelamentos e experiência mobile',
        'groups' => [
            [
                'title' => 'Parcelamentos e uso no celular',
                'items' => [
                    ['type' => 'added', 'text' => 'Lançamentos parcelados passaram a gerar as parcelas mensais vinculadas, com distribuição precisa dos centavos e datas de vencimento válidas.'],
                    ['type' => 'added', 'text' => 'O Finba.se tornou-se instalável no dispositivo, com cartões adaptados a telas pequenas e uma tela para momentos sem conexão.'],
                    ['type' => 'changed', 'text' => 'O painel e os formulários passaram a formatar os valores conforme a moeda e as preferências de localização do usuário.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-07-12',
        'version' => null,
        'title' => 'Configuração inicial personalizada',
        'groups' => [
            [
                'title' => 'Primeiro acesso',
                'items' => [
                    ['type' => 'added', 'text' => 'O assistente de primeiro acesso passou a reunir idioma, localização e recursos opcionais. As escolhas também podem ser ajustadas pelo perfil.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-07-06',
        'version' => null,
        'title' => 'Expansão da gestão financeira',
        'groups' => [
            [
                'title' => 'Organização das finanças',
                'items' => [
                    ['type' => 'added', 'text' => 'O painel ganhou filtros por mês e ano, totais de receitas e despesas, saldo e resumo por categoria.'],
                    ['type' => 'added', 'text' => 'O modo avançado reuniu recursos como pessoas, subcategorias e empréstimos. Vendas a prazo passaram a gerar contas a receber.'],
                    ['type' => 'added', 'text' => 'O acompanhamento mensal de contribuições começou com o resumo de dízimos e o registro de entregas.'],
                ],
            ],
        ],
    ],
    [
        'date' => '2026-05-16',
        'version' => null,
        'title' => 'Fundação do Finba.se',
        'groups' => [
            [
                'title' => 'Início do projeto',
                'items' => [
                    ['type' => 'added', 'text' => 'O Finba.se nasceu como um organizador de finanças pessoais, com autenticação e a base para registrar e classificar movimentações.'],
                ],
            ],
        ],
    ],
];
