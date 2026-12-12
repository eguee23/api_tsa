<?php

// Responde los preflight CORS (OPTIONS). Sin esto Slim devuelve 405 y el navegador
// bloquea las peticiones del front (login con JSON, peticiones con X-Auth-Token).
$app->options('/{routes:.+}', function ($request, $response) {
    return $response;
});

/*$app->post("/create-guest","GuestEntryController:createGuest");

$app->get("/view-guests" ,"GuestEntryController:viewGuests");

$app->get("/get-single-guest/{id}","GuestEntryController:getSingleGuest");

$app->patch("/edit-single-guest/{id}","GuestEntryController:editGuest");

$app->delete("/delete-guest/{id}","GuestEntryController:deleteGuest");

$app->get("/count-guests" ,"GuestEntryController:countGuests");*/



$app->group("/auth",function() use ($app){

    $app->post("/login","AuthController:Login");
    $app->post("/register","AuthController:Register");
    $app->get("/session" , "AuthController:session");
    $app->post("/logout" , "AuthController:logout");
    $app->post("/recovery" , "AuthController:recovery");
    $app->post("/recoveryT/tokevalidate" , "AuthController:tokenValidateRecovery");
    $app->post("/recoveryP/newPassword" , "AuthController:newPassword");
});

$app->group("/pagos", function() use ($app){
    $app->post("/save" , "PagoController:save");
    $app->get("/all" , "PagoController:all");
    $app->patch("/reversado/{id}" , "PagoController:reversarPago");
    $app->get("/{id}" , "PagoController:findOne");
    $app->get("/suma/mes" , "PagoController:sumaMes");
    $app->post("/findByBetween" , "PagoController:findByBetween");
    $app->get("/estado/cargue" , "PagoController:buscarEstadoCargue");
    $app->get("/actualizarcargue/{id}" , "PagoController:updatedDescargue");

});

$app->group("/clientes" , function() use($app){
    $app->post("/deuda" , "ClienteController:deudas");
});

$app->group("/merkas" , function() use($app){
    $app->post("/save" , "PagoMerkasController:save");
    $app->post("/count" , "PagoMerkasController:countPagos");
    $app->post("/all" , "PagoMerkasController:all");
    $app->get("/count/estado" , "PagoMerkasController:countEstado");
    $app->patch("/edit/{id}" , "PagoMerkasController:updateReciboCaja");
    $app->post("/pagoscontrol" , "PagoMerkasController:findByBetween");
});

$app->group("/sorteo" , function() use ($app){
    $app->get("/ramdon/{id}" , "SorteoController:findByMunicipio"); 
    $app->patch("/edit/{id}" , "SorteoController:updateById");
    $app->get("/ganadores/all" , "SorteoController:getGanadores");
});

//buscar por contratos

$app->group("/contratos" , function() use ($app){
    $app->get("/findByCus/{id}" , "ContratoController:findByCus");
    $app->post("/saveEncuesta" , "ContratoController:preferenciaFactura");
    $app->post("/gps/save" , "ContratoGPSController:save");
    $app->post("/gps/list" , "ContratoGPSController:getContratoGps");
    $app->get("/municipios/{id}" , "ContratoGPSController:findMunicipios");
    $app->get("/barrios/{id}" , "ContratoGPSController:findBarrios");
    #gps betwenn
    $app->post("/gps/findByBetween" , "ContratoGPSController:findByBetween");
    $app->get("/gps/findById/{id}" , "ContratoGPSController:gpsFindById");
    $app->patch("/gps/updatedContratoGps/{id}" , "ContratoGPSController:updatedContratoGps");
});

//facturas
$app->group("/facturas" , function() use ($app){
    $app->post("/findByOne" , "FacturaController:findByOne");
});

//uploads
$app->group("/uploads" , function() use($app){
    $app->post("/origin" , "UploadsController:uploads");
    $app->get("/listCategoria/{count}/{categoria}" , "UploadsController:listCategoria");
    $app->delete("/delete/{id}" , "UploadsController:delete");
    $app->get("/supergiros/cargue/{id}/{filename}" , "UploadsController:supergirosCargue");
});

//usuarios
$app->group("/usuarios" , function() use($app){
    $app->get("/list/{id}" , "UsuarioController:List");
    $app->get("/findByName/{name}" , "UsuarioController:findByName");
    $app->delete("/delete/{id}" , "UsuarioController:deleteById");
    $app->patch("/edit/{id}" , "UsuarioController:updateById");
    $app->get("/findByIdempresa/{id}" , "UsuarioController:findByIdempresa");
    $app->get("/firmaElectronica/generate/{id}" , "UsuarioController:generateFirmaElectronica");
    $app->get("/findKeyById/{id}" , "UsuarioController:findKeyById");
    $app->patch("/updatedPassword/{id}" , "UsuarioController:updatedPassword");
    $app->post("/datospersonales/save" , "DatosPersonalesController:save");
    $app->get("/datospersonales/findbyid/{id}" , "DatosPersonalesController:findById");
    $app->patch("/datospersonales/updated/{id}" , "DatosPersonalesController:updated");
    $app->post("/findnameempresa" , "UsuarioController:findByNameAndEmpresa");
    $app->patch("/updatedUser/{id}", "UsuarioController:updatedUserMailAndPass");
    #buscar usuarios por nombre y empresa
    $app->post("/find/name/empresa" , "UsuarioController:findNameAndEmpresa");
    $app->post("/imagen/update" , "UsuarioController:changeImagen");
    #perfil propio (siempre el usuario de la sesión)
    $app->get("/me" , "PerfilController:me");
    $app->patch("/me/password" , "PerfilController:cambiarPassword");
    $app->patch("/me/contacto" , "PerfilController:contacto");
    $app->post("/me/imagen" , "PerfilController:imagen");
    $app->post("/me/llave" , "PerfilController:llave");
    $app->post("/me/telegram/{accion}" , "PerfilController:telegram");
});

//roles

$app->group("/roles" , function() use ($app){
    $app->get("/list" , "RolesController:findByRole");
    $app->get("/sidebar/{role}","RolesController:findSidebarByRol");
    $app->get("/rol/{role}" , "RolesController:findRoleByRol");
    #cargar relations
    $app->post("/relations/save" , "RolesController:saveRelations");
    #grupo menu
    $app->get("/group/list" ,   "RolesController:findByGroup");
    $app->post("/group/save" , "RolesController:saveGroup");
    #Vistas
    $app->get("/views/list" ,   "RolesController:findByViews");
    $app->post("/views/save" ,  "RolesController:saveView");
    
});

//sistema de gestion sst
$app->group("/seguridad" , function() use ($app){

    ##Preguntas
    /*$app->get("/preguntas/findbypermisoandempleado" , "SGEmpleadoAptitudController:find_init_aptitud");
    ;
    $app->get("/preguntas/validate" , "SGEmpleadoAptitudController:validate");*/
    $app->get("/preguntas/aptitudbypermiso/{id}" , "SGPermisoAptitudController:find_by_permiso");
    $app->get("/preguntas/aptitudupdate/{id}" , "SGPermisoAptitudController:update_status_permiso_aptitud");
    $app->get("/preguntas/validate/{id}" , "SGPermisoAptitudController:validate_aptitud");
    $app->put("/preguntas/empleadosaptitud" , "SGEmpleadoAptitudController:update_aptitud");
    $app->get("/preguntas/empleadosaptitud/{id}" , "SGEmpleadoAptitudController:find_by_id_permiso_aptitud");
    $app->get("/preguntas/findbypermisoempleado" , "SGPermisoAptitudController:find_by_permiso_and_empleado");
    $app->post("/preguntas/create" , "SGPermisoAptitudController:create");
    $app->post("/preguntas/init" , "SGPermisoAptitudController:init");
    $app->post("/preguntas/responder" , "SGPermisoAptitudController:responder");

    #Reportes
    $app->post("/reportes/treeNode" , "SGReportesController:treeNode");
    $app->get("/reportes/kilometros" , "SGReportesController:reporte_vehiculo_kilometraje");
    $app->get("/reportes/vehiculos" , "SGReportesController:reporte_permiso_vehicular");
    $app->get("/reportes/vehiculos/resumen" , "SGReportesController:resumen_flota");
    $app->get("/reportes/permisos/indicadores" , "SGIndicadoresPermisosController:indicadores");

    #observaciones
    $app->post("/observacion/save" , "SGObservacionController:save");
    $app->get("/observacion/{id}" , "SGObservacionController:findByIdPermiso");
    $app->delete("/observacion/{id}" , "SGObservacionController:delete");
    $app->post("/observacion/img" , "SGObservacionController:imagen");


    #clasificaciones
    $app->post("/clasificacion/save" , "SGClasificacionController:save");
    $app->get("/clasificacion/list" , "SGClasificacionController:list");
    $app->patch("/clasificacion/{id}" , "SGClasificacionController:update");
    $app->delete("/clasificacion/{id}" , "SGClasificacionController:delete");
    #peligros
    $app->get("/peligro/catalogo" , "SGPeligroController:catalogo");
    $app->post("/peligro/save" , "SGPeligroController:save");
    $app->patch("/peligro/{id}" , "SGPeligroController:update");
    $app->patch("/peligro/{id}/estado" , "SGPeligroController:estado");
    $app->post("/peligro/list" , "SGPeligroController:list");
    $app->delete("/peligro/deleteById/{id}" , "SGPeligroController:deleteById");
    #controles
    $app->post("/controles/save" , "SGControlesController:save");
    $app->patch("/controles/{id}" , "SGControlesController:update");
    $app->get("/controles/findByPeligro/{id}" , "SGControlesController:findByPeligro");
    $app->delete("/controles/deleteById/{id}" , "SGControlesController:deleteById");

    #generalidades
    #reporta disct de empresa
    $app->get("/generalidades/disct/{id}" , "SGGeneralidadesController:tipoDisct");
    $app->post("/generalidades/findByTipo" , "SGGeneralidadesController:findByTipo");
    $app->post("/generalidades/save" , "SGGeneralidadesController:save");
    $app->get("/generalidades/catalogo" , "SGGeneralidadesController:catalogo");
    $app->patch("/generalidades/{id}" , "SGGeneralidadesController:update");
    $app->patch("/generalidades/{id}/estado" , "SGGeneralidadesController:estado");

    #permiso de trabajo
    $app->post("/permiso/save" , "SGPermisoController:save");
    $app->get("/permiso/findByUsuarioOpen/{id}" , "SGPermisoController:findByUsuarioOpen");
    $app->get("/permiso/findById/{id}" , "SGPermisoController:findById");
    $app->get("/permiso/findByIdEmpresa/{id}", "SGPermisoController:findByIdEmpresa");
    $app->post("/permiso/findByIdUsuarioActive" , "SGPermisoController:findByIdUsuarioActive");
    $app->delete("/permiso/inactive/{id}" , "SGPermisoController:inactive");
    $app->delete("/permiso/cerrado/{id}" , "SGPermisoController:cerrado");
    #informacion de permiso completa para firmar
    $app->get("/permiso/final/{id}" , "SGPermisosEmpleadosController:permisoFinal");


    #peligros_empleado
    $app->post("/permisosPeligros/save" , "SGPermisosPeligrosController:save");
    $app->delete("/permisosPeligros/delete/{id}" , "SGPermisosPeligrosController:delete");
    $app->get("/permisosPeligros/listByPermiso/{id}" , "SGPermisosPeligrosController:listByPermiso");

    #tiposPermisos
    $app->get("/tipoTrabajo/{id}" , "SGTipoTrabajoController:getTipoTrabajo");

    #empleados_permisos
    $app->post("/permisosEmpleados/save" , "SGPermisosEmpleadosController:save");
    $app->get("/permisosEmpleados/list/{id}" , "SGPermisosEmpleadosController:findByIdpermiso");
    $app->delete("/permisosEmpleados/deleteById/{id}" , "SGPermisosEmpleadosController:deleteById");
    $app->get("/permisosEmpleados/findByEmpleado/{id}" , "SGPermisosEmpleadosController:findByEmpleado");
    $app->post("/permisosEmpleados/firmarEmpleado" , "SGPermisosEmpleadosController:firmarEmpleado");
    $app->post("/permisosJefes/firmarPermiso" , "SGPermisosEmpleadosController:firmarJefe");
    $app->get("/permisosEmpleados/active/{id}" , "SGPermisosEmpleadosController:listEmpleado");
    $app->post("/permisosEmpleados/info" , "SGPermisosEmpleadosController:inforParaFirmaEmpleado");
    $app->post("/permisosEmpleados/infoAdd" , "SGPermisosEmpleadosController:infoParaFirmarCreadorEmpleado");
  

    $app->post("/permisosEmpleados/findByIdPermisoAndIdUser" , "SGPermisosEmpleadosController:firmaFindByIdPermisoAndIdUser");
    #empleado_generalidades
    $app->post("/empleadoGeneralidades/create" , "SGEmpleadoGeneralidadesController:create");
    $app->post("/empleadoGeneralidades/findByEmpleadoAndPermisoAndTipo" , "SGEmpleadoGeneralidadesController:findByEmpleadoAndPermisoAndTipo");
    $app->post("/empleadoGeneralidades/findByEmpleadoPermisoTrabajoIsNotNull" , "SGEmpleadoGeneralidadesController:findByEmpleadoPermisoTrabajoIsNotNull");
    $app->patch("/empleadoGeneralidades/editActive/{id}" , "SGEmpleadoGeneralidadesController:editActive");
    $app->post("/empleadoGeneralidades/preoperacional" , "SGEmpleadoGeneralidadesController:preoperacional");
    $app->post("/empleadoGeneralidades/preoperacional/guardar" , "SGEmpleadoGeneralidadesController:guardarPreoperacional");

    #empresa
    $app->get("/empresa/list" , "SGEmpresaController:list");
    $app->get("/empresa/config" , "SGEmpresaController:config");
    $app->patch("/empresa/updated/{id}" , "SGEmpresaController:updated");

    #emailsend
    $app->post("/sendMail/tokenFirma" , "SGEmailController:sendMailFirma");
    $app->post("/tokenFirma/validate" , "SGEmailController:validateToken");
    $app->post("/firma/empleado/panel" , "SGFirmaEmpleadoController:panel");

    #notificaciones telegram (token de firma)
    $app->get("/telegram/config" , "SGTelegramController:getConfig");
    $app->post("/telegram/config" , "SGTelegramController:saveConfig");
    $app->post("/telegram/probar" , "SGTelegramController:probar");
    $app->get("/telegram/usuarios" , "SGTelegramController:usuarios");
    $app->post("/telegram/usuarios/{id}/enlace" , "SGTelegramController:generarEnlace");
    $app->post("/telegram/usuarios/{id}/vincular" , "SGTelegramController:vincularManual");
    $app->post("/telegram/usuarios/{id}/prueba" , "SGTelegramController:prueba");
    $app->delete("/telegram/usuarios/{id}" , "SGTelegramController:desvincular");
    $app->post("/telegram/sincronizar" , "SGTelegramController:sincronizar");
    $app->get("/telegram/historial" , "SGTelegramController:historial");

    #vehiculos
    $app->post("/vehiculo/save" , "SGVehiculoController:save");
    $app->get("/vehiculo/listFindByIdUsuario/{id}" , "SGVehiculoController:listFindByIdUsuario");
    $app->get("/vehiculo/findById/{id}" , "SGVehiculoController:findById");
    $app->get("/vehiculo/listFindByEmpresa/{id}" , "SGVehiculoController:listFindByEmpresa");
    $app->delete("/vehiculo/delete/{id}" , "SGVehiculoController:deleteById");
    $app->patch("/vehiculo/updated/{id}" , "SGVehiculoController:updated");
    $app->post("/vehiculo/findByEmpresaAndPlaca" , "SGVehiculoController:findByEmpresaAndPlaca");

    #preoperacion vehiculos
    $app->post("/permisosVehiculos/save" , "SGPermisosVehiculoController:save");
    $app->get("/permisosVehiculos/findByPermiso/{id}" , "SGPermisosVehiculoController:findByPermiso");
    $app->delete("/permisosVehiculos/delete/{id}" , "SGPermisosVehiculoController:delete");
    $app->patch("/permisosVehiculos/updated/{id}" , "SGPermisosVehiculoController:updated");
    $app->post("/permisosVehiculos/panel" , "SGPermisosVehiculoController:panel");
    $app->post("/permisosVehiculos/inspeccion/guardar" , "SGPermisosVehiculoController:guardarInspeccion");
    
    #generalidesvehiculo
    $app->get("/vehiculoGeneralidades/disctItem/{id}" , "SGVehiculoGeneralidadesController:disctGeneralidades");
    $app->post("/vehiculoGeneralidades/findByNameGeneralidadesVehiculos" , "SGVehiculoGeneralidadesController:findByNameGeneralidadesVehiculos");
    $app->patch("/vehiculoGeneralidades/editInspeccion/{id}" , "SGVehiculoGeneralidadesController:editInspeccion");
    $app->patch("/vehiculoGeneralidades/editDisctTrailer/{id}" , "SGVehiculoGeneralidadesController:editDisctTrailer");

    #Documentos
    $app->post("/documento/save" , "SGDocumentoController:save");
    $app->post("/documento/findByTipo" , "SGDocumentoController:findByTipo");
    $app->get("/documento/{id}" , "SGDocumentoController:getDocumentoUrl");

    #firmas
    $app->get("/firmas/panel" , "SGFirmaController:panel");
    $app->post("/firmas/asignar" , "SGFirmaController:asignar");
    $app->patch("/firmas/{id}/estado" , "SGFirmaController:estado");
    $app->post("/firmas/{id}/reasignar" , "SGFirmaController:reasignar");
    $app->post("/firmas/{id}/llave" , "SGFirmaController:generarLlave");
    $app->post("/firmas/save" , "SGFirmaController:save");
    $app->get("/firmas/findByIdEmpresa/{id}" , "SGFirmaController:getFindByIdEmpresa");
    $app->get("/firmas/all" , "SGFirmaController:findAll");

    #detalleFirmas
    $app->post("/detalle/firmas" , "SGDetalleFirmasController:create");
    $app->get("/detalle/firmas/{id}" , "SGDetalleFirmasController:listByIdPermiso");
    $app->post("/detalle/firmar" , "SGDetalleFirmasController:firmarPermisoJefes");

});

#marcas
$app->group("/marcas" , function() use ($app) { 
    #save
    $app->post("/save" , "MarcasController:save");
    $app->get("/list" , "MarcasController:list");
    $app->delete("/delete/{id}" , "MarcasController:delete");
});


//#inventario
$app->group("/inventario" , function() use ($app){
    #save
    $app->post("/articulo/save" , "InventarioArticuloController:save");
    $app->get("/articulo/list" , "InventarioArticuloController:list");
    $app->post("/articulo/findByName" , "InventarioArticuloController:findByName");

    #proveedor
    $app->post("/proveedor/save" , "InventarioProveedorController:save");
    $app->get("/proveedor/list" , "InventarioProveedorController:list");

    #bodegas
    $app->post("/bodega/save" , "InventarioBodegaController:save");
    $app->get("/bodega/list" , "InventarioBodegaController:list");

    #ingresos
    $app->post("/ingreso/save" , "InventarioIngresoController:save");
    $app->get("/ingreso/list" , "InventarioIngresoController:list");
    $app->get("/ingreso/findById/{id}" , "InventarioIngresoController:findById");
    $app->post("/ingreso/findByBetween" , "InventarioIngresoController:findByBetween");

    #detalleingreso
    $app->post("/ingresoDetalle/save" , "InventarioIngresoDetalleController:save");
    $app->get("/ingresoDetalle/findDetalleByIngresoId/{id}" , "InventarioIngresoDetalleController:findDetalleByIngresoId");
    $app->get("/ingresoDetalle/sumByIngresoId/{id}" , "InventarioIngresoDetalleController:sumByIngresoId");
    $app->delete("/ingresoDetalle/deleteById/{id}" , "InventarioIngresoDetalleController:deleteById");

    ##inventarioxBodega
    $app->get("/kardex/list/{id}" , "InventarioBodegaArticuloController:listKardex");

    #transferencia entre bodegas
    $app->post("/transbodega/save" , "InventarioTransferenciaBodegasController:save");
    $app->post("/transbodega/between", "InventarioTransferenciaBodegasController:findByBetween");
    $app->delete("/transbodega/delete/{id}" , "InventarioTransferenciaBodegasController:delete");

});

/***generar pdf */
$app->group("/pdf", function() use ($app){
    $app->get("/permiso/{id}" , "generarPdfController:permisoAlturas");
    $app->get("/preoperacional/{id}" , "PdfPreoperacionalController:preoperacional");
    $app->get("/permisosEmpleados/{id}" , "SGPermisosEmpleadosController:getListEmpleadosWithDatosPersonales");
} );


/**
 * :::::::::::::::::::TICKETS*/
 $app->group("/tickets" , function() use ($app){
    $app->post("/save" , "TicketCategoriaController:create");
    $app->get("/list" , "TicketCategoriaController:list");


    #tickets
    $app->post("/ticket/save" , "TicketTicketController:save");
    $app->get("/ticket/list/{id}" , "TicketTicketController:listEstado");
    $app->get("/ticket/find/{id}" , "TicketTicketController:findbyid");
    $app->patch("/ticket/updated/{id}" , "TicketTicketController:updated");

    #detalle
    $app->post("/detalle/save" , "TicketDetalleController:create");
    $app->get("/detalle/find/{id}" , "TicketDetalleController:findByIdTicket");

 });

 /**notifications */
 $app->group("/notifications" , function() use($app){
    $app->get("/all","SGNotificationsController:list_by_five");
    $app->put("/changeEstado/{id}","SGNotificationsController:updated");
 });
 