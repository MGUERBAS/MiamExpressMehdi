<?php
// musiques_menu_helper.php
// Liste blanche des musiques sélectionnables par les propriétaires pour la page
// menu.php de leur restaurant. On ne stocke JAMAIS une URL venant du client :
// seule la clé est enregistrée en BDD (restaurants.musique_menu), l'URL réelle
// est toujours résolue côté serveur à partir de cette liste.

function fh_musiques_menu_disponibles(): array {
    return [
        'default' => ['label' => 'Par défaut (Nintendo eShop - July 2014)', 'url' => null],
        'eshop_sept2015' => ['label' => 'Nintendo eShop - September 2015', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/September 2015 Nintendo eShop Music.mp3'],
        'eshop_mai2019' => ['label' => 'Nintendo eShop - May 2019', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/23. May 2019 (3DS & Wii U).mp3'],
        'nte_talk_humor_01' => ['label' => 'NTE - Music_Talk_Humor_01', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Talk_Humor_01_Loop_bpm83_44.wav'],
        'nte_room_CoffeeBar_Close' => ['label' => 'NTE - Music_Sence_Room_CoffeeBar_Close', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_CoffeeBar_Close_bpm90_44.wav'],
        'nte_city_shop_basic' => ['label' => 'NTE - Music_City_Shop_Basic', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_Shop_Basic_bpm82_44.wav'],
        'nte_yijinran_normal_night' => ['label' => 'NTE - Music_City_YiJinRan_Normal_Night', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_YiJinRan_Normal_Night_bpm90_44.wav'],
        'nte_HuiZhanZhongXin_Day' => ['label' => 'NTE - Music_City_HuiZhanZhongXin_Day', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_HuiZhanZhongXin_Day_bpm115_44.wav'],
        'nte_car_modification_shop' => ['label' => 'NTE - Music_Car_Modification_Shop', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_Car_Modification_Shop_bpm160_44.wav'],
        'nte_city_room_clicky_fast_food' => ['label' => 'NTE - Music_Room_Clicky_Fast_Food', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_KaJiMa_bpm95_44.wav'],
        'nte_room_city_porsche' => ['label' => 'NTE - Showroom de voiture Porsche', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_Porsche_bpm114_44.wav'],
        "hsr_La_messe_de_l'athee" => ['label' => "HSR - La Messe de l'athée", 'url' => "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/La Messe de l'athée.mp3"],
        'eshop_dsi' => ['label' => 'Nintendo eShop DSi Theme', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Nintendo DSi Shop Theme (High Quality, 2019 Remastered).mp3'],
        'rustboro_city_pokemon' => ['label' => 'Mérouville - Pokémon Ruby Oméga & Sapphire Alpha', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Rustboro City - Pokémon Omega Ruby & Alpha Sapphire OST.mp3'],
        'chill_lobby' => ['label' => 'NTE - Librairie de la Baleine Blanche', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_BaiJingShuDian_bpm75.wav'],
        'nte_city_dianche' => ['label' => 'NTE - Station de Tramway', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_City_DianChe_bpm100_44.wav'],
        'nte_room_city_chongwudian' => ['label' => 'NTE - Animalerie', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_ChongWuDian_bpm130_44.wav'],
        'nte_room_city_dianyingyuan' => ['label' => 'NTE - Cinema Floe', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_DianYingYuan_bpm87_44.wav'],
        'nte_room_city_mdskj' => ['label' => 'NTE - Locaux de Mind Direct Technology', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_MDSKJ_bpm85_44.wav'],
        'nte_room_city_mianbaodian' => ['label' => "NTE - Boulangerie d'Alice", 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_MianBaoDian_bpm110_44.wav'],
        'nte_room_city_qingkongtajiuba' => ['label' => "NTE - Restaurant de la Skytower d'Hethereau", 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_QingKongTaJiuBa_bpm86_44.wav'],
        'nte_room_city_shop_basic_02' => ['label' => 'NTE - Shop_Basic_02', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_Shop_Basic_02_bpm100_44.wav'],
        'nte_room_city_zhaoxiangguan' => ['label' => 'NTE - Studio Film Orbit', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_ZhaoXiangGuan_bpm85.wav'],
        'nte_room_city_zhiansuo' => ['label' => "Poste de police de H.P.S", 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Sence_Room_City_ZhiAnSuo_bpm65_44.wav'],
        'nte_talk_positive_01' => ['label' => "NTE - Music_Talk_Positive", 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_Talk_Positive_01_bpm91_44.wav'],
        'nte_ui_car_modification' => ['label' => "NTE - Music_UI_Car_Modification", 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Music_UI_Car_Modification_bpm145_44.wav'],
        // 'acnh_mairie' => ['label' => 'Animal Crossing - Mairie', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Mairie - Animal Crossing New Horizons OST.mp3'],
        // 'wiiu_mii_editor' => ['label' => 'Wii U - Mii Editor', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Mii Editor - Mii Maker (Wii U) OST.mp3'],
        // 'wiiu_compte' => ['label' => 'Wii U - Paramètres du compte', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Account Settings Wii U System Music.mp3'],
        // 'switch_news' => ['label' => 'Nintendo Switch - News', 'url' => 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/News - Nintendo Switch Music.mp3'],
    ];
}

/**
 * Résout la clé stockée en BDD vers une URL de musique jouable.
 * Retourne null si "default" ou clé inconnue → l'appelant garde son comportement actuel.
 */
function fh_resoudre_musique_menu(?string $cle): ?string {
    if (!$cle) return null;
    $musiques = fh_musiques_menu_disponibles();
    return $musiques[$cle]['url'] ?? null;
}